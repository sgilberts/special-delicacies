import axios, { type AxiosRequestConfig } from "axios";

const rawBase = import.meta.env.VITE_API_BASE_URL;
const baseURL = rawBase && !rawBase.includes("example.com") ? rawBase : "/api/v1";

const api = axios.create({
  baseURL,
  withCredentials: true,
  headers: {
    Accept: "application/json",
  },
});

api.interceptors.request.use((config) => {
  const token =
    typeof window !== "undefined"
      ? sessionStorage.getItem("special_delicacies_token") ||
        localStorage.getItem("special_delicacies_token")
      : null;
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});

const getCache = new Map<string, { expiresAt: number; promise: Promise<unknown> }>();

export function invalidateCachedGets(prefix?: string): void {
  if (!prefix) {
    getCache.clear();
    return;
  }
  for (const key of getCache.keys()) {
    if (key.startsWith(prefix)) getCache.delete(key);
  }
}

export async function cachedGet<T = unknown>(
  url: string,
  ttlMs = 15_000,
  config?: AxiosRequestConfig,
): Promise<T> {
  const cacheKey = `${url}:${JSON.stringify(config?.params ?? {})}`;
  const now = Date.now();
  const existing = getCache.get(cacheKey);
  if (existing && existing.expiresAt > now) {
    return existing.promise as Promise<T>;
  }
  const promise = api.get<T>(url, config).then((res) => res.data).catch((err) => {
    getCache.delete(cacheKey);
    throw err;
  });
  getCache.set(cacheKey, { expiresAt: now + ttlMs, promise });
  return promise;
}

export default api;
