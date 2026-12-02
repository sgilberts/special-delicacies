import axios from "axios";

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

export default customerApi;
