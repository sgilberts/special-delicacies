import { StrictMode } from "react";
import { createRoot } from "react-dom/client";
import { BrowserRouter } from "react-router-dom";
import App from "./App";
import "./index.css";
import "./App.css";
import { ThemeProvider } from "@/app/providers/ThemeProvider";
import { AccentProvider } from "@/app/providers/AccentProvider";
import BrandThemeBridge from "@/app/providers/BrandThemeBridge";
import { AuthProvider } from "@/app/providers/AuthContext";
import { CustomerAccountProvider } from "@/app/providers/CustomerAccountProvider";
import { ConfirmProvider } from "@/components/ui/ConfirmDialog";
import { ToastProvider } from "@/components/ui/Toast";
import AppErrorBoundary from "@/components/ui/AppErrorBoundary";

createRoot(document.getElementById("root")!).render(
  <StrictMode>
    <AppErrorBoundary>
    <BrowserRouter>
      <ThemeProvider>
        <AccentProvider>
          <BrandThemeBridge />
          <AuthProvider>
            <CustomerAccountProvider>
              <ConfirmProvider>
                <ToastProvider>
                  <App />
                </ToastProvider>
              </ConfirmProvider>
            </CustomerAccountProvider>
          </AuthProvider>
        </AccentProvider>
      </ThemeProvider>
    </BrowserRouter>
    </AppErrorBoundary>
  </StrictMode>,
);
