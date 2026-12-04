<?php

namespace App\Models;

use App\Traits\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Comment extends Model
{
    use BelongsToWorkspace, HasFactory;

    protected $fillable = [
        'workspace_id',
        'project_id',
        'work_item_id',
        'page_id',
        'user_id',
        'type',
        'is_work_log',
        'content',
        'attachments',
        'mentioned_user_ids',
    ];

    protected $casts = [
        'is_work_log' => 'boolean',
        'attachments' => 'array',
        'mentioned_user_ids' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function workItem(): BelongsTo
    {
        return $this->belongsTo(WorkItem::class);
    }

    public function page(): BelongsTo
    {
        return $this->belongsTo(Page::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Devuelve los adjuntos con URLs internas resueltas dinámicamente según el origen de la petición.
     */
    public function resolvedAttachments(): array
    {
        $attachments = $this->attachments ?? [];
        if (empty($attachments)) {
            return [];
        }

        $resolved = [];
        foreach ($attachments as $index => $att) {
            if (! is_array($att)) {
                continue;
            }

            $isInternal = ! empty($att['file_path'])
                || (! empty($att['url']) && str_contains((string) $att['url'], '/api/v1/comments/'));

            if ($isInternal) {
                $att['url'] = url("/api/v1/comments/{$this->id}/attachments/{$index}");
            }

            $resolved[] = $att;
        }

        return $resolved;
    }
}
