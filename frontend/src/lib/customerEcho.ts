import Echo from "laravel-echo";
import Pusher from "pusher-js";
import { resolveRealtimeConfig } from "./realtimeConfig";
import { customerToken } from "./customerProfile";

/**
 * A second realtime client, authenticated with the customer token.
 *
 * The staff client in `lib/echo.ts` always sends the staff bearer token, and a
 * browser can hold a staff session and a customer session at the same time.
 * Customer account channels therefore use their own socket so a private channel
 * authorises as the customer it belongs to, never as the signed-in staff member.
 */
let instance: Echo<"reverb"> | null = null;

const config = resolveRealtimeConfig({
  broadcaster: import.meta.env.VITE_BROADCAST_DRIVER as string,
  pusherKey: import.meta.env.VITE_PUSHER_APP_KEY as string,
  reverbKey: import.meta.env.VITE_REVERB_APP_KEY as string,
  apiBaseUrl: import.meta.env.VITE_API_BASE_URL as string,
  reverbHost: import.meta.env.VITE_REVERB_HOST as string,
  currentHost: window.location.hostname,
});

/** The customer realtime client, or null when realtime is not configured. */
export function getCustomerEcho(): Echo<"reverb"> | null {
  if (config.disabled) return null;
  if (instance) return instance;

  // Required by pusher-js to be on window; harmless if lib/echo.ts set it first.
  (window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

  const channelAuthorization = {
    endpoint: config.authEndpoint,
    transport: "ajax" as const,
    headersProvider: () => ({
      Accept: "application/json",
      Authorization: `Bearer ${customerToken() ?? ""}`,
    }),
  };

  instance = (config.broadcaster === "pusher"
    ? new Echo({
        broadcaster: "pusher" as const,
        key: config.key,
        cluster: import.meta.env.VITE_PUSHER_APP_CLUSTER as string,
        forceTLS: true,
        channelAuthorization,
      })
    : new Echo({
        broadcaster: "reverb" as const,
        key: config.key,
        wsHost: config.wsHost,
        wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 8080),
        wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME as string) === "https",
        enabledTransports: ["ws", "wss"] as Array<"ws" | "wss">,
        channelAuthorization,
      })) as Echo<"reverb">;

  return instance;
}

/** Close the customer socket and forget it (used on sign-out). */
export function resetCustomerEcho(): void {
  if (!instance) return;
  try {
    instance.disconnect();
  } catch {
    // A socket that never connected needs no teardown.
  }
  instance = null;
}
