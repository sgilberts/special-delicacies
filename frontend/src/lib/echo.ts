import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

// Required by pusher-js to be on window
(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

function getToken(): string {
  try {
    return sessionStorage.getItem('special_delicacies_token') ?? '';
  } catch {
    return '';
  }
}

const broadcaster = (import.meta.env.VITE_BROADCAST_DRIVER as string) || 'reverb';

// VITE_BROADCAST_DRIVER=none disables realtime for deployments without a
// broadcast server. Pages then use their polling fallbacks instead of opening a
// socket that can never connect.
function createDisabledEcho() {
  const channel = {
    listen: () => channel,
    listenToAll: () => channel,
    notification: () => channel,
    subscribed: () => channel,
    error: () => channel,
    stopListening: () => channel,
    stopListeningToAll: () => channel,
  };
  return {
    connector: { pusher: { connection: { state: 'disconnected', bind() {}, unbind() {} } } },
    private: () => channel,
    channel: () => channel,
    join: () => channel,
    leave: () => undefined,
    leaveChannel: () => undefined,
    disconnect: () => undefined,
    socketId: () => null,
  };
}

// A relative base (or none at all) is normal in development, where the API is
// same-origin, so the auth endpoint is built without assuming an absolute URL.
const apiBase = (import.meta.env.VITE_API_BASE_URL as string) || '/api/v1';
const apiOrigin = /^https?:\/\//i.test(apiBase)
  ? apiBase.replace(/\/$/, '').replace(/\/api\/v1$/, '')
  : '';
const authEndpoint = `${apiOrigin}/api/v1/broadcasting/auth`;
const channelAuthorization = {
  endpoint: authEndpoint,
  transport: 'ajax' as const,
  headersProvider: () => ({
    Accept: 'application/json',
    Authorization: `Bearer ${getToken()}`,
  }),
};
const broadcasterKey =
  broadcaster === 'pusher'
    ? (import.meta.env.VITE_PUSHER_APP_KEY as string) || (import.meta.env.VITE_REVERB_APP_KEY as string)
    : (import.meta.env.VITE_REVERB_APP_KEY as string);

// pusher-js throws while constructing a client without a key, which would take
// the whole app down before it mounts. Without a key there is no socket to
// open, so the disabled client is used and pages keep their polling fallbacks.
const realtimeDisabled = broadcaster === 'none' || broadcaster === 'null' || !broadcasterKey;

const echo = realtimeDisabled
  ? (createDisabledEcho() as unknown as Echo<'reverb'>)
  : broadcaster === 'pusher'
  ? new Echo({
      broadcaster: 'pusher' as const,
      key: broadcasterKey,
      cluster: import.meta.env.VITE_PUSHER_APP_CLUSTER as string,
      forceTLS: true,
      channelAuthorization,
    })
  : new Echo({
      broadcaster: 'reverb' as const,
      key: broadcasterKey,
      wsHost: (import.meta.env.VITE_REVERB_HOST as string) || new URL(apiBase, window.location.origin).hostname,
      wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 8080),
      wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
      forceTLS: (import.meta.env.VITE_REVERB_SCHEME as string) === 'https',
      enabledTransports: ['ws', 'wss'] as Array<'ws' | 'wss'>,
      channelAuthorization,
    });

export default echo;
