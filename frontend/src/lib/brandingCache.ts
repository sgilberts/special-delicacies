import type { PublicContentResponse } from "@/types/api";

const STORAGE_KEY = "sd.branding.v1";
const MAX_AGE_MS = 30 * 24 * 60 * 60 * 1000;

/**
 * The last branding the server confirmed, kept so the very first React paint —
 * and the inline bootstrap in index.html — can show the restaurant's own logo
 * and favicon instead of a default mark. It is only ever a cache: the live
 * `/content` response validates it and replaces it, and a changed
 * `branding_version` invalidates the derived favicon / logo URLs.
 */
export interface BrandingSnapshot {
  savedAt: number;
  version: string;
  name: string;
  logo: string | null;
  favicon: string | null;
  accent: string | null;
  loaderEnabled: boolean;
}

export function readCachedBranding(): BrandingSnapshot | null {
  try {
    const raw = window.localStorage.getItem(STORAGE_KEY);
    if (!raw) return null;
    const parsed = JSON.parse(raw) as BrandingSnapshot;
    if (!parsed || typeof parsed.savedAt !== "number" || typeof parsed.name !== "string") return null;
    if (Date.now() - parsed.savedAt > MAX_AGE_MS) return null;
    return parsed;
  } catch {
    return null;
  }
}

export function writeCachedBranding(
  content: PublicContentResponse,
  resolved: { logo: string | null; favicon: string | null },
): void {
  try {
    const snapshot: BrandingSnapshot = {
      savedAt: Date.now(),
      version: content.branding_version ?? "",
      name: content.restaurant_name || "Special Delicacies",
      logo: resolved.logo,
      favicon: resolved.favicon,
      accent: content.theme_accent ?? null,
      loaderEnabled: content.page_loader_enabled !== false,
    };
    window.localStorage.setItem(STORAGE_KEY, JSON.stringify(snapshot));
  } catch {
    // A full or blocked storage area only costs the instant first paint.
  }
}

export function clearCachedBranding(): void {
  try {
    window.localStorage.removeItem(STORAGE_KEY);
  } catch {
    // Nothing to do.
  }
}

/** The favicon the brand resolves to: the uploaded favicon, else the logo. */
export function faviconSource(content: Pick<PublicContentResponse, "favicon_url" | "restaurant_logo">): string | null {
  return content.favicon_url || content.restaurant_logo || null;
}
