import Echo from 'laravel-echo';
import Pusher from 'pusher-js';

// Required by pusher-js to be on window
(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

export type Realtime = Echo<'reverb'>;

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

const authEndpoint = `${(import.meta.env.VITE_API_BASE_URL as string).replace(/\/$/, '').replace(/\/api\/v1$/, '')}/api/v1/broadcasting/auth`;

/**
 * One Echo instance per authenticated identity. Staff and customers hold
 * different tokens and may only authorise their own channels, so each side
 * builds its own connection through this factory.
 */
export function createRealtime(getToken: () => string): Realtime {
  const channelAuthorization = {
    endpoint: authEndpoint,
    transport: 'ajax' as const,
    headersProvider: () => ({
      Accept: 'application/json',
      Authorization: `Bearer ${getToken()}`,
    }),
  };

  if (broadcaster === 'none' || broadcaster === 'null') {
    return createDisabledEcho() as unknown as Realtime;
  }

  if (broadcaster === 'pusher') {
    return new Echo({
      broadcaster: 'pusher' as const,
      key: (import.meta.env.VITE_PUSHER_APP_KEY as string) || (import.meta.env.VITE_REVERB_APP_KEY as string),
      cluster: import.meta.env.VITE_PUSHER_APP_CLUSTER as string,
      forceTLS: true,
      channelAuthorization,
    }) as unknown as Realtime;
  }

  return new Echo({
    broadcaster: 'reverb' as const,
    key: import.meta.env.VITE_REVERB_APP_KEY as string,
    wsHost: (import.meta.env.VITE_REVERB_HOST as string) || new URL(import.meta.env.VITE_API_BASE_URL as string).hostname,
    wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 8080),
    wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
    forceTLS: (import.meta.env.VITE_REVERB_SCHEME as string) === 'https',
    enabledTransports: ['ws', 'wss'] as Array<'ws' | 'wss'>,
    channelAuthorization,
  }) as unknown as Realtime;
}
