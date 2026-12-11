import { StrictMode } from "react";
import { BrowserRouter } from "react-router-dom";
import App from "@/App";
import { ThemeProvider } from "@/app/providers/ThemeProvider";
import { AccentProvider } from "@/app/providers/AccentProvider";
import BrandThemeBridge from "@/app/providers/BrandThemeBridge";
import { AuthProvider } from "@/app/providers/AuthContext";
import { CustomerAccountProvider } from "@/app/providers/CustomerAccountProvider";
import { ConfirmProvider } from "@/components/ui/ConfirmDialog";
import { ToastProvider } from "@/components/ui/Toast";
import AppErrorBoundary from "@/components/ui/AppErrorBoundary";

/**
 * The complete application tree, from the error boundary down.
 *
 * It lives here — rather than inline in `main.tsx` — so the tree can be
 * mounted again from scratch after a failure that only a fresh tree can
 * repair (see `mountApp`).
 */
export default function AppRoot() {
  return (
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
    </StrictMode>
  );
}
