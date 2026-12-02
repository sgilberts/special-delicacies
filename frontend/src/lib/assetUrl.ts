export function assetUrl(path?: string | null): string | null {
  if (!path) return null;
  const trimmed = path.trim();
  if (!trimmed) return null;
  if (/^(https?:|data:|blob:|\/)/i.test(trimmed)) {
    return trimmed;
  }
  return `/${trimmed.replace(/^\/+/, "")}`;
}
