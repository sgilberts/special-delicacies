import type { ReactNode } from "react";
import { Navigate, useLocation } from "react-router-dom";

export default function CustomerProtectedRoute({ children }: { children: ReactNode }) {
  const location = useLocation();
  const token =
    typeof window !== "undefined"
      ? sessionStorage.getItem("special_delicacies_customer_token") ||
        localStorage.getItem("special_delicacies_customer_token")
      : null;

  if (!token) {
    return <Navigate to="/account/login" state={{ from: location }} replace />;
  }

  return <>{children}</>;
}
