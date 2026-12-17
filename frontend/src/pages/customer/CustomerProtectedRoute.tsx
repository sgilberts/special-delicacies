import type { ReactNode } from "react";
import { Navigate, useLocation } from "react-router-dom";

export default function CustomerProtectedRoute({ children }: { children: ReactNode }) {
  const location = useLocation();
  const token =
    typeof window !== "undefined"
      ? sessionStorage.getItem("special_delicacies_customer_token") ||
        localStorage.getItem("special_delicacies_customer_token")
      : null;
  // A remembered sign-in is carried by an HttpOnly cookie, so the stored account
  // record also counts as an active session; the API clears both if it expires.
  const rememberedAccount =
    typeof window !== "undefined"
      ? sessionStorage.getItem("special_delicacies_customer") ||
        localStorage.getItem("special_delicacies_customer")
      : null;

  if (!token && !rememberedAccount) {
    return <Navigate to="/account/login" state={{ from: location }} replace />;
  }

  return <>{children}</>;
}
