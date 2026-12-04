export type EnvironmentType = "development" | "production";

// When NEXT_PUBLIC_API_URL is unset or empty, use same-origin relative paths ("")
// If an explicit URL is provided (e.g., during standalone or cross-origin setups), strip trailing slash.
const rawApiUrl = process.env.NEXT_PUBLIC_API_URL?.trim();
export const WEB_URL = rawApiUrl ? rawApiUrl.replace(/\/+$/, "") : "";

export const LOGIN_URL = process.env.NEXT_PUBLIC_LOGIN_ROUTE || "";
export const APP_DOC_URL = process.env.NEXT_PUBLIC_SDI_APP_DOC_URL || "";
export const REPORT_API_URL = process.env.NEXT_PUBLIC_REPORT_API_URL || "";
export const ENVIRONMENT: EnvironmentType = (process.env.NEXT_PUBLIC_ENVIRONMENT as EnvironmentType) || "development";

export const API_URL = (service: string, version: string) => {
  return `${WEB_URL}/${service}/api/${version}`;
};

export const API_BASE_URL = `${WEB_URL}/api/v1`;

/**
 * Normalizes internal API asset URLs (e.g. attachments) to the configured WEB_URL
 * (same-origin relative path in production) and appends the auth token query param if needed.
 */
export function resolveApiAssetUrl(rawUrl?: string | null, token?: string | null): string {
  if (!rawUrl) return "";

  let baseUrl = rawUrl;
  if (rawUrl.startsWith("/api/")) {
    baseUrl = `${WEB_URL}${rawUrl}`;
  } else {
    try {
      const parsed = new URL(rawUrl);
      if (parsed.pathname.startsWith("/api/")) {
        baseUrl = `${WEB_URL}${parsed.pathname}${parsed.search}`;
      }
    } catch {
      baseUrl = rawUrl;
    }
  }

  if (token && !baseUrl.includes("token=")) {
    const separator = baseUrl.includes("?") ? "&" : "?";
    baseUrl = `${baseUrl}${separator}token=${encodeURIComponent(token)}`;
  }

  return baseUrl;
}
