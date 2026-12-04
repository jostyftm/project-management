<?php

namespace App\Services;

use App\Mail\UserMentionedMail;
use App\Mail\WorkItemCommentMail;
use App\Models\Comment;
use App\Models\Page;
use App\Models\User;
use App\Models\WorkItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CommentService
{
    public function __construct(
        protected NotificationService $notificationService,
        protected ActivityService $activityService
    ) {}

    /**
     * Create a comment on a work item or a page, with automatic mentions parsing and notifications.
     */
    public function createComment(array $data, User $author, ?UploadedFile $file = null): Comment
    {
        return DB::transaction(function () use ($data, $author, $file) {
            $workspaceId = $data['workspace_id'];
            $workItemId = $data['work_item_id'] ?? null;
            $pageId = $data['page_id'] ?? null;
            $content = $data['content'];
            $projectId = $data['project_id'] ?? null;

            // Extract mentioned user IDs from explicit array or regex @[id] or @username
            $mentionedUserIds = $data['mentioned_user_ids'] ?? [];

            // If string contains @mention, also lookup user by username or email
            preg_match_all('/@([a-zA-Z0-9_.-]+)/', $content, $matches);
            if (! empty($matches[1])) {
                $matchedHandles = $matches[1];
                $foundUsers = User::query()
                    ->where(function ($q) use ($matchedHandles) {
                        $q->whereIn('name', $matchedHandles)
                            ->orWhereIn('email', $matchedHandles)
                            ->orWhereIn('id', $matchedHandles);
                    })
                    ->pluck('id')
                    ->all();

                $mentionedUserIds = array_unique(array_merge($mentionedUserIds, $foundUsers));
            }

            // Remove author from mentioned list to avoid self-notification
            $mentionedUserIds = array_values(array_filter($mentionedUserIds, fn ($id) => (string) $id !== (string) $author->id));

            $workItem = null;
            if ($workItemId) {
                $workItem = WorkItem::findOrFail($workItemId);
                $projectId = $projectId ?: $workItem->project_id;
            }

            $page = null;
            if ($pageId) {
                $page = Page::findOrFail($pageId);
                $projectId = $projectId ?: $page->project_id;
            }

            $caption = trim((string) ($data['caption'] ?? ''));
            $attachments = $data['attachments'] ?? [];
            if ($file && $projectId) {
                $diskName = config('filesystems.default');
                $filePath = $file->store("projects/{$projectId}/comments", $diskName);
                $fileName = $file->getClientOriginalName();
                $fileSize = $file->getSize();
                $fileMime = $file->getClientMimeType();

                $attachments[] = [
                    'name' => $fileName,
                    'file_path' => $filePath,
                    'disk' => $diskName,
                    'mime' => $fileMime,
                    'size' => $fileSize,
                    'caption' => $caption ?: null,
                    'url' => null,
                ];
            }

            // Determine is_work_log and type:
            // Regla: si trae imagen/adjunto, SÓLO computa como work_log si tiene caption descriptivo (>= 5 chars)
            $hasAttachments = ! empty($attachments);
            $hasValidCaption = false;
            foreach ($attachments as $att) {
                if (! empty($att['caption']) && mb_strlen(trim($att['caption'])) >= 5) {
                    $hasValidCaption = true;
                    break;
                }
            }

            $explicitWorkLog = filter_var($data['is_work_log'] ?? false, FILTER_VALIDATE_BOOLEAN) || (($data['type'] ?? '') === 'WORK_LOG');
            $isWorkLog = $hasAttachments ? $hasValidCaption : $explicitWorkLog;
            $commentType = $isWorkLog ? 'WORK_LOG' : 'COMMENT';

            $comment = Comment::create([
                'workspace_id' => $workspaceId,
                'project_id' => $projectId,
                'work_item_id' => $workItemId,
                'page_id' => $pageId,
                'user_id' => $author->id,
                'type' => $commentType,
                'is_work_log' => $isWorkLog,
                'content' => $content,
                'attachments' => $attachments,
                'mentioned_user_ids' => $mentionedUserIds,
            ]);

            // Guardar ruta relativa para adjuntos (la URL absoluta se resuelve por petición)
            if (! empty($attachments)) {
                $updatedAttachments = [];
                foreach ($comment->attachments as $index => $att) {
                    $att['url'] = "/api/v1/comments/{$comment->id}/attachments/{$index}";
                    $updatedAttachments[] = $att;
                }
                $comment->update(['attachments' => $updatedAttachments]);
            }

            // Handle Work Item context
            if ($workItem) {
                $action = match (true) {
                    $hasAttachments && $hasValidCaption => 'EVIDENCE_SUBMITTED',
                    $isWorkLog => 'WORK_LOG',
                    default => 'COMMENTED',
                };

                // 1. Log activity
                $this->activityService->logActivity(
                    $workspaceId,
                    $projectId,
                    $author->id,
                    'WORK_ITEM',
                    $workItem->id,
                    $action,
                    [
                        'comment_id' => $comment->id,
                        'preview' => Str::limit($content, 80),
                        'is_work_log' => $isWorkLog,
                        'has_attachments' => $hasAttachments,
                        'has_caption' => $hasValidCaption,
                        'caption' => $caption ?: null,
                    ]
                );

                $frontendUrl = rtrim(config('app.frontend_url', 'http://localhost:3000'), '/');
                $targetUrl = "/projects/{$projectId}?item={$workItem->id}";
                $fullWorkItemUrl = $frontendUrl.$targetUrl;

                // 2. Notify assignee or creator if not the author
                $candidateRecipients = array_filter([
                    $workItem->created_by,
                    $workItem->lead_id,
                ], fn ($id) => $id && (string) $id !== (string) $author->id && ! in_array($id, $mentionedUserIds));

                foreach (array_unique($candidateRecipients) as $recipientId) {
                    $commentMailable = new WorkItemCommentMail(
                        workItem: $workItem->loadMissing('project'),
                        comment: $comment,
                        author: $author,
                        workItemUrl: $fullWorkItemUrl
                    );
                    $this->notificationService->sendNotification(
                        $workspaceId,
                        $recipientId,
                        $author->id,
                        'COMMENT',
                        'WORK_ITEM',
                        $workItem->id,
                        "Nuevo comentario en [{$workItem->identifier}] {$workItem->title}",
                        "{$author->name} comentó: \"".Str::limit($content, 80).'"',
                        $targetUrl,
                        $commentMailable
                    );
                }

                // 3. Notify mentioned users
                foreach ($mentionedUserIds as $mentionedId) {
                    $mentionedUser = User::find($mentionedId);
                    $mentionMailable = $mentionedUser ? new UserMentionedMail(
                        recipient: $mentionedUser,
                        actor: $author,
                        contextTitle: "[{$workItem->identifier}] {$workItem->title}",
                        contentSnippet: $content,
                        targetUrl: $fullWorkItemUrl
                    ) : null;

                    $this->notificationService->sendNotification(
                        $workspaceId,
                        $mentionedId,
                        $author->id,
                        'MENTION',
                        'WORK_ITEM',
                        $workItem->id,
                        "Te mencionaron en [{$workItem->identifier}] {$workItem->title}",
                        "{$author->name} te mencionó en una discusión: \"".Str::limit($content, 80).'"',
                        $targetUrl,
                        $mentionMailable
                    );
                }
            }

            // Handle Page context
            if ($page) {
                $frontendUrl = rtrim(config('app.frontend_url', 'http://localhost:3000'), '/');
                $targetUrl = "/pages/{$page->id}";
                $fullPageUrl = $frontendUrl.$targetUrl;

                if ($page->created_by && (string) $page->created_by !== (string) $author->id && ! in_array($page->created_by, $mentionedUserIds)) {
                    $this->notificationService->sendNotification(
                        $workspaceId,
                        $page->created_by,
                        $author->id,
                        'COMMENT',
                        'PAGE',
                        $page->id,
                        "Nuevo comentario en la página \"{$page->title}\"",
                        "{$author->name} comentó en tu página: \"".Str::limit($content, 80).'"',
                        $targetUrl
                    );
                }

                // Notify mentioned users
                foreach ($mentionedUserIds as $mentionedId) {
                    $mentionedUser = User::find($mentionedId);
                    $mentionMailable = $mentionedUser ? new UserMentionedMail(
                        recipient: $mentionedUser,
                        actor: $author,
                        contextTitle: "Página: {$page->title}",
                        contentSnippet: $content,
                        targetUrl: $fullPageUrl
                    ) : null;

                    $this->notificationService->sendNotification(
                        $workspaceId,
                        $mentionedId,
                        $author->id,
                        'MENTION',
                        'PAGE',
                        $page->id,
                        "Te mencionaron en la página \"{$page->title}\"",
                        "{$author->name} te mencionó: \"".Str::limit($content, 80).'"',
                        $targetUrl,
                        $mentionMailable
                    );
                }
            }

            return $comment->load(['user']);
        });
    }

    /**
     * List all comments for a work item in chronological order.
     */
    public function listForWorkItem(int|string $workItemId): Collection
    {
        return Comment::query()
            ->where('work_item_id', $workItemId)
            ->with(['user'])
            ->oldest()
            ->get();
    }

    /**
     * List all comments for a page in chronological order.
     */
    public function listForPage(int|string $pageId): Collection
    {
        return Comment::query()
            ->where('page_id', $pageId)
            ->with(['user'])
            ->oldest()
            ->get();
    }

    /**
     * Delete a comment.
     */
    public function deleteComment(int|string $commentId, User $user): void
    {
        $comment = Comment::findOrFail($commentId);

        // Allow deletion if user is author or has administrative role
        if ((string) $comment->user_id !== (string) $user->id) {
            abort(403, 'No tienes permisos para eliminar este comentario.');
        }

        $comment->delete();
    }
}
