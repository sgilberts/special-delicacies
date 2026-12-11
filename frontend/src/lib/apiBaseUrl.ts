const OVERRIDE_KEY = "special_delicacies_api_base_url";
const API_SUFFIX = /\/api\/v1\/?$/i;
const listeners = new Set<(baseUrl: string) => void>();

function cleanBaseUrl(value: string): string {
  let trimmed = value.trim().replace(/\/+$/, "");
  if (!trimmed) throw new Error("Enter the backend URL.");
  if (!trimmed.startsWith("/") && !/^https?:\/\//i.test(trimmed)) trimmed = `https://${trimmed}`;

  const currentOrigin = typeof window === "undefined" ? "https://localhost" : window.location.origin;
  const url = new URL(trimmed, currentOrigin);
  if (url.protocol !== "https:" && url.protocol !== "http:") {
    throw new Error("The backend URL must use HTTP or HTTPS.");
  }

  const path = url.pathname.replace(/\/+$/, "");
  const apiPath = API_SUFFIX.test(path) ? path.replace(/\/+$/, "") : `${path}/api/v1`;
  return url.origin === currentOrigin && !/^https?:\/\//i.test(trimmed)
    ? apiPath
    : `${url.origin}${apiPath}`;
}

function isDevelopmentHost(hostname: string): boolean {
  return hostname === "localhost" || hostname === "127.0.0.1" || hostname.endsWith(".local");
}

function inferProductionBaseUrl(): string {
  if (typeof window !== "undefined" && window.location.hostname === "sd.ihosteller.com") {
    return "https://sd-api.ihosteller.com/api/v1";
  }
  return "/api/v1";
}

export function getApiBaseUrl(): string {
  if (typeof window !== "undefined") {
    const override = window.localStorage.getItem(OVERRIDE_KEY);
    if (override) {
      try {
        return cleanBaseUrl(override);
      } catch {
        window.localStorage.removeItem(OVERRIDE_KEY);
      }
    }
  }

  const configured = (import.meta.env.VITE_API_BASE_URL ?? "").trim();
  if (configured && !configured.includes("example.com")) {
    try {
      const configuredUrl = new URL(configured, typeof window === "undefined" ? "https://localhost" : window.location.origin);
      if (typeof window !== "undefined" && !isDevelopmentHost(window.location.hostname) && isDevelopmentHost(configuredUrl.hostname)) {
        return inferProductionBaseUrl();
      }
      return cleanBaseUrl(configured);
    } catch {
      // Invalid build-time values fall through to the safe host-based default.
    }
  }

  return inferProductionBaseUrl();
}

export function getApiOrigin(): string {
  return new URL(getApiBaseUrl(), typeof window === "undefined" ? "https://localhost" : window.location.origin).origin;
}

export function setApiBaseUrlOverride(value: string): string {
  const normalized = cleanBaseUrl(value);
  if (typeof window === "undefined") return normalized;
  window.localStorage.setItem(OVERRIDE_KEY, normalized);
  listeners.forEach((listener) => listener(normalized));
  return normalized;
}

export function clearApiBaseUrlOverride(): void {
  if (typeof window === "undefined") return;
  window.localStorage.removeItem(OVERRIDE_KEY);
  const baseUrl = getApiBaseUrl();
  listeners.forEach((listener) => listener(baseUrl));
}

export function hasApiBaseUrlOverride(): boolean {
  return typeof window !== "undefined" && Boolean(window.localStorage.getItem(OVERRIDE_KEY));
}

export function subscribeApiBaseUrl(listener: (baseUrl: string) => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}
