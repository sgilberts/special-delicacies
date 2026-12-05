import axios from "axios";
import { installPrefetch } from "@/lib/prefetch";

const rawBase = import.meta.env.VITE_API_BASE_URL;
const baseURL = rawBase && !rawBase.includes("example.com") ? rawBase : "/api/v1";

const customerApi = axios.create({
  baseURL,
  withCredentials: true,
  headers: {
    Accept: "application/json",
  },
});

customerApi.interceptors.request.use((config) => {
  const token =
    typeof window !== "undefined"
      ? sessionStorage.getItem("special_delicacies_customer_token") ||
        localStorage.getItem("special_delicacies_customer_token")
      : null;
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});

// The branded loader hands its prepared customer reads to the destination page.
const { prefetch } = installPrefetch(customerApi, () =>
  sessionStorage.getItem("special_delicacies_customer_token") ||
  localStorage.getItem("special_delicacies_customer_token") ||
  "cookie",
);

/** Warm a customer route's critical GET for the page that mounts next. */
export function prefetchCustomerGet<T = unknown>(url: string, config?: import("axios").AxiosRequestConfig) {
  return prefetch<T>(url, config);
}

/**
 * Drop a customer session that the API has already rejected (an expired or
 * revoked token). Without this the protected route keeps seeing a token and
 * the portal bounces the customer between an error and the page it cannot load.
 */
export function clearCustomerSession(): void {
  if (typeof window === "undefined") return;
  for (const store of [sessionStorage, localStorage]) {
    store.removeItem("special_delicacies_customer_token");
    store.removeItem("special_delicacies_customer");
  }
}

export default customerApi;
