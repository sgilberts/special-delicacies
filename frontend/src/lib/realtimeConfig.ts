/**
 * Pure resolution of the realtime client configuration.
 *
 * Kept free of `import.meta.env`, `window` and the pusher client so the rules
 * can be unit tested: which broadcaster runs, whether realtime is disabled,
 * which key authenticates private channels, where the auth endpoint lives and
 * which host the socket dials. `lib/echo.ts` reads the environment once and
 * feeds it in.
 */

export interface RealtimeEnv {
  /** `VITE_BROADCAST_DRIVER`; defaults to `reverb`. */
  broadcaster?: string | null;
  /** `VITE_PUSHER_APP_KEY`. */
  pusherKey?: string | null;
  /** `VITE_REVERB_APP_KEY`. */
  reverbKey?: string | null;
  /** `VITE_API_BASE_URL`; may be absolute, relative or absent. */
  apiBaseUrl?: string | null;
  /** `VITE_REVERB_HOST`; overrides the host derived from the API base. */
  reverbHost?: string | null;
  /** The current page host, used when no absolute API base is configured. */
  currentHost?: string | null;
}

export interface RealtimeConfig {
  /** True when no socket can be opened, so callers keep their polling paths. */
  disabled: boolean;
  broadcaster: "pusher" | "reverb";
  key: string;
  /** Absolute when the API base is absolute, otherwise same-origin. */
  authEndpoint: string;
  wsHost: string;
}

const API_SUFFIX = /\/api\/v1\/?$/i;

/**
 * The origin used for same-site URLs. An absolute API base keeps its origin; a
 * relative (or missing) one has none, because the API is same-origin.
 */
export function resolveApiOrigin(apiBaseUrl?: string | null): string {
  const value = (apiBaseUrl ?? "").trim();

  if (!/^https?:\/\//i.test(value)) return "";

  return value.replace(/\/+$/, "").replace(API_SUFFIX, "");
}

export function resolveRealtimeConfig(env: RealtimeEnv): RealtimeConfig {
  const requested = (env.broadcaster ?? "").trim().toLowerCase();
  const broadcaster: "pusher" | "reverb" = requested === "pusher" ? "pusher" : "reverb";

  const key = (
    broadcaster === "pusher" ? env.pusherKey || env.reverbKey : env.reverbKey
  )?.trim() ?? "";

  const explicitlyOff = requested === "none" || requested === "null";
  const disabled = explicitlyOff || key === "";

  const apiBase = (env.apiBaseUrl ?? "").trim();
  const apiOrigin = resolveApiOrigin(apiBase);
  const apiHostname = apiOrigin ? new URL(apiOrigin).hostname : "";
  const wsHost = (env.reverbHost ?? "").trim() || apiHostname || (env.currentHost ?? "").trim();

  return {
    disabled,
    broadcaster,
    key,
    authEndpoint: `${apiOrigin}/api/v1/broadcasting/auth`,
    wsHost,
  };
}
