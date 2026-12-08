import type { AxiosInstance, AxiosRequestConfig, AxiosResponse } from "axios";

type GetFn = AxiosInstance["get"];

interface PrefetchedEntry {
  promise: Promise<AxiosResponse<unknown>>;
  expiresAt: number;
  /** After the destination page consumes the response, an immediate remount
   *  (React Strict Mode, an auth refresh) reuses it instead of re-requesting. */
  reuseUntil: number;
}

const PREFETCH_TTL_MS = 30_000;
const REUSE_WINDOW_MS = 2_000;

/**
 * Give an API client a one-shot prefetch hand-off.
 *
 * The branded loader warms a destination route's critical GETs through
 * `prefetch`. When the destination page mounts and issues the same GET, it
 * consumes that response instead of making a second request, so the loader does
 * not disappear only for the page to start the same blocking load again. A
 * prefetched URL is only ever reused for the same identity and query, and only
 * once the loader has actually requested it — no other request changes shape.
 */
export function installPrefetch(instance: AxiosInstance, identity: () => string) {
  const prefetched = new Map<string, PrefetchedEntry>();
  const originalGet = instance.get.bind(instance) as GetFn;

  const keyFor = (url: string, config?: AxiosRequestConfig): string => {
    const params = config?.params
      ? JSON.stringify(config.params, Object.keys(config.params as Record<string, unknown>).sort())
      : "";
    return `${identity()}:${url}:${params}`;
  };

  const prefetch = <T = unknown>(url: string, config?: AxiosRequestConfig): Promise<AxiosResponse<T>> => {
    const key = keyFor(url, config);
    const existing = prefetched.get(key);
    if (existing) return existing.promise as Promise<AxiosResponse<T>>;

    const promise = originalGet<T>(url, config);
    const entry: PrefetchedEntry = {
      promise: promise as Promise<AxiosResponse<unknown>>,
      expiresAt: Date.now() + PREFETCH_TTL_MS,
      reuseUntil: 0,
    };
    prefetched.set(key, entry);
    entry.promise.catch(() => {
      if (prefetched.get(key) === entry) prefetched.delete(key);
    });

    return promise;
  };

  instance.get = ((url: string, config?: AxiosRequestConfig) => {
    const key = keyFor(url, config);
    const hit = prefetched.get(key);

    if (hit) {
      if (hit.reuseUntil === 0 && hit.expiresAt > Date.now()) {
        hit.reuseUntil = Date.now() + REUSE_WINDOW_MS;
        return hit.promise;
      }
      if (hit.reuseUntil > Date.now()) return hit.promise;
      prefetched.delete(key);
    }

    return originalGet(url, config);
  }) as GetFn;

  return { prefetch };
}
