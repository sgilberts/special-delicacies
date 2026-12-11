import axios from "axios";
import { installPrefetch } from "@/lib/prefetch";
import { getApiBaseUrl, subscribeApiBaseUrl } from "@/lib/apiBaseUrl";

const api = axios.create({
  baseURL: getApiBaseUrl(),
  withCredentials: true,
  headers: {
    Accept: "application/json",
  },
});

subscribeApiBaseUrl((baseURL) => { api.defaults.baseURL = baseURL; });

// The branded loader hands its prepared reads to the destination page.
const { prefetch } = installPrefetch(api, () =>
  `${sessionStorage.getItem("special_delicacies_token") || "cookie"}:${localStorage.getItem("special_delicacies_user") || ""}`,
);

/** Warm a destination route's critical GET for the page that mounts next. */
export function prefetchGet<T = unknown>(url: string, config?: import("axios").AxiosRequestConfig) {
  return prefetch<T>(url, config);
}

const getCache = new Map<string, { expiresAt: number; request: Promise<import("axios").AxiosResponse<unknown>> }>();

/** Reuse fresh public reads across routes and collapse concurrent identical requests. */
export function cachedGet<T>(url: string, ttlMs = 30_000, config?: import("axios").AxiosRequestConfig): Promise<import("axios").AxiosResponse<T>> {
  const token = sessionStorage.getItem("special_delicacies_token") || "cookie";
  const identity = localStorage.getItem("special_delicacies_user") || "";
  const params = config?.params ? JSON.stringify(config.params, Object.keys(config.params).sort()) : "";
  const key = `${token}:${identity}:${url}:${params}`;
  const cached = getCache.get(key);
  if (cached && cached.expiresAt > Date.now()) return cached.request as Promise<import("axios").AxiosResponse<T>>;

  const request = api.get<T>(url, config);
  getCache.set(key, { expiresAt: Date.now() + ttlMs, request: request as Promise<import("axios").AxiosResponse<unknown>> });
  request.catch(() => {
    if (getCache.get(key)?.request === request) getCache.delete(key);
  });
  return request;
}

export function invalidateCachedGets(prefix?: string): void {
  if (!prefix) {
    getCache.clear();
    return;
  }
  for (const key of getCache.keys()) {
    if (key.includes(prefix)) getCache.delete(key);
  }
}

api.interceptors.request.use((config) => {
  const staffToken = sessionStorage.getItem("special_delicacies_token");
  const isPost = config.method?.toLowerCase() === "post";
  const isOrderSubmission = isPost && /\/orders\/?$/.test(config.url ?? "");
  // A signed-in customer's booking is linked to their account so it appears in
  // their reservation history; the public endpoint treats the token as optional.
  const isReservationSubmission = isPost && /\/reservations\/?$/.test(config.url ?? "");
  const customerToken = isOrderSubmission || isReservationSubmission
    ? sessionStorage.getItem("special_delicacies_customer_token") || localStorage.getItem("special_delicacies_customer_token")
    : null;
  const token = customerToken || staffToken;
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }

  // If not FormData, default Content-Type to application/json
  if (!(config.data instanceof FormData) && !config.headers["Content-Type"]) {
    config.headers["Content-Type"] = "application/json";
  }

  return config;
});

api.interceptors.response.use((response) => {
  if (response.config.method && response.config.method.toLowerCase() !== "get") invalidateCachedGets();
  return response;
});

export default api;
