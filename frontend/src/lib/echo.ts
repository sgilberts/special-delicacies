type ListenerCallback = (payload: Record<string, unknown>) => void;

class NoopChannel {
  private listeners = new Map<string, ListenerCallback[]>();

  listen<T = Record<string, unknown>>(event: string, callback: (payload: T) => void) {
    const list = this.listeners.get(event) ?? [];
    list.push(callback as ListenerCallback);
    this.listeners.set(event, list);
    return this;
  }

  stopListening(event: string) {
    this.listeners.delete(event);
    return this;
  }

  whisper() {
    return this;
  }
}

const echo = {
  channel(_name: string) {
    return new NoopChannel();
  },
  private(_name: string) {
    return new NoopChannel();
  },
  leaveChannel(_name: string) {
    // no-op when WebSocket broadcaster is disabled
  },
  leave(_name: string) {
    // no-op
  },
};

export default echo;
