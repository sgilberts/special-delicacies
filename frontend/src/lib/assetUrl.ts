/** Resolve uploaded paths against the API host instead of the current web host. */
export function assetUrl(path?: string | null): string | null {
  if (!path) return null;
  const trimmed = path.trim();
  if (!trimmed) return null;
  const apiBase = import.meta.env.VITE_API_BASE_URL as string | undefined;
  const apiOrigin = apiBase ? new URL(apiBase, window.location.origin).origin : window.location.origin;

  if (/^(data:|blob:)/i.test(trimmed)) return trimmed;

  // Legacy values may carry a duplicated storage prefix ("storage/storage/…"
  // or "public/storage/…"); collapse it so the file still resolves.
  const normalized = trimmed.replace(/^(?:public\/)?storage\/(?:storage\/)+/i, "storage/");
  const singleStorage = (pathname: string) => pathname.replace(/^\/(?:storage\/)+/i, "/storage/");

  if (/^https?:/i.test(normalized)) {
    const parsed = new URL(normalized);
    // Files uploaded by Laravel belong to the API host even when a stored URL
    // was originally generated while APP_URL pointed at the frontend host.
    return parsed.pathname.startsWith("/storage/")
      ? `${apiOrigin}${singleStorage(parsed.pathname)}${parsed.search}${parsed.hash}`
      : normalized;
  }

  const normalizedPath = normalized.startsWith("/") ? normalized : `/${normalized}`;
  return `${apiOrigin}${singleStorage(normalizedPath)}`;
}

/**
 * An asset URL carrying the server's branding fingerprint, so a replaced logo
 * or favicon is requested fresh while an unchanged one stays cached.
 */
export function versionedAssetUrl(path?: string | null, version?: string | null): string | null {
  const href = assetUrl(path);
  if (!href || !version) return href;
  if (/^(data:|blob:)/i.test(href)) return href;
  const url = new URL(href, window.location.origin);
  url.searchParams.set("v", version);
  return url.toString();
}

export function faviconType(href: string): string {
  const pathname = new URL(href, window.location.origin).pathname.toLowerCase();
  if (pathname.endsWith(".png")) return "image/png";
  if (pathname.endsWith(".svg")) return "image/svg+xml";
  if (pathname.endsWith(".jpg") || pathname.endsWith(".jpeg")) return "image/jpeg";
  if (pathname.endsWith(".webp")) return "image/webp";
  return "image/x-icon";
}

export function applyFavicon(path?: string | null, version?: string | null): void {
  const href = versionedAssetUrl(path, version);
  if (!href) return;
  // Keep exactly one authoritative icon link. The app shell's shipped favicon
  // must never compete with the one configured in Restaurant Settings.
  document.querySelectorAll('link[rel~="icon"]').forEach((existing) => existing.remove());
  const icon = document.createElement("link");
  icon.id = "app-favicon";
  icon.rel = "icon";
  icon.href = href;
  icon.type = faviconType(href);
  document.head.appendChild(icon);
}
