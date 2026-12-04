import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { resolveRealtimeConfig } from './realtimeConfig';

// Required by pusher-js to be on window
(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

function getToken(): string {
  try {
    return sessionStorage.getItem('special_delicacies_token') ?? '';
  } catch {
    return '';
  }
}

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

const config = resolveRealtimeConfig({
  broadcaster: import.meta.env.VITE_BROADCAST_DRIVER as string,
  pusherKey: import.meta.env.VITE_PUSHER_APP_KEY as string,
  reverbKey: import.meta.env.VITE_REVERB_APP_KEY as string,
  apiBaseUrl: import.meta.env.VITE_API_BASE_URL as string,
  reverbHost: import.meta.env.VITE_REVERB_HOST as string,
  currentHost: window.location.hostname,
});

const channelAuthorization = {
  endpoint: config.authEndpoint,
  transport: 'ajax' as const,
  headersProvider: () => ({
    Accept: 'application/json',
    Authorization: `Bearer ${getToken()}`,
  }),
};

// pusher-js throws while constructing a client without a key, which would take
// the whole app down before it mounts. Without a key there is no socket to
// open, so the disabled client is used and pages keep their polling fallbacks.
const echo = config.disabled
  ? (createDisabledEcho() as unknown as Echo<'reverb'>)
  : config.broadcaster === 'pusher'
  ? new Echo({
      broadcaster: 'pusher' as const,
      key: config.key,
      cluster: import.meta.env.VITE_PUSHER_APP_CLUSTER as string,
      forceTLS: true,
      channelAuthorization,
    })
  : new Echo({
      broadcaster: 'reverb' as const,
      key: config.key,
      wsHost: config.wsHost,
      wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 8080),
      wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
      forceTLS: (import.meta.env.VITE_REVERB_SCHEME as string) === 'https',
      enabledTransports: ['ws', 'wss'] as Array<'ws' | 'wss'>,
      channelAuthorization,
    });

export default echo;
