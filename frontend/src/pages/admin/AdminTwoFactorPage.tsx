import { Link, useLocation, useNavigate } from "react-router-dom";
import { motion, useReducedMotion } from "framer-motion";
import { ShieldCheck } from "lucide-react";
import AuthShell from "@/components/auth/AuthShell";
import TwoFactorChallengeForm from "@/components/auth/TwoFactorChallengeForm";
import TwoFactorEnrollmentPanel from "@/components/auth/TwoFactorEnrollmentPanel";
import { MotionPage, SD_SPRING } from "@/components/ui/MotionPrimitives";
import { useAuth } from "@/app/providers/useAuth";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import type { AuthUser } from "@/types/api";
import type { TwoFactorChallenge } from "@/lib/twoFactor";

type TwoFactorLocationState = {
  mode?: "challenge" | "enrollment";
  challenge?: TwoFactorChallenge;
  remember?: boolean;
};

export default function AdminTwoFactorPage() {
  const { login } = useAuth();
  const { content } = useRestaurantContent();
  const restaurantName = useRestaurantName();
  const reduce = useReducedMotion();
  const navigate = useNavigate();
  const location = useLocation();
  const state = (location.state as TwoFactorLocationState | null) ?? {};
  const challenge = state.challenge;
  const mode = state.mode === "enrollment" ? "enrollment" : "challenge";

  const finish = (data: Record<string, unknown>) => {
    const token = typeof data.token === "string" ? data.token : null;
    const user = data.user as AuthUser | undefined;
    if (!user) {
      navigate("/admin/login", { replace: true });
      return;
    }
    login(token, user);
    navigate("/admin", { replace: true });
  };

  return (
    <AuthShell
      backTo="/"
      backLabel="Public site"
      brandName={restaurantName}
      brandLogo={content.restaurant_logo}
    >
      <MotionPage className="relative flex min-h-[calc(100vh-64px)] items-center justify-center px-4 py-10 text-[var(--color-text)]">
        <div className="auth-card w-full max-w-xl rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] p-6 shadow-[var(--shadow-lg)] sm:p-9">
          <div className="flex items-center gap-3">
            <div className="grid h-11 w-11 shrink-0 place-items-center rounded-2xl border border-[var(--accent-border)] bg-[var(--accent-bg)] text-[var(--color-accent)]">
              <ShieldCheck className="h-5 w-5" aria-hidden="true" />
            </div>
            <div>
              <p className="text-[11px] font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">
                {restaurantName}
              </p>
              <h1 className="font-display text-2xl font-extrabold tracking-tight">
                {mode === "enrollment" ? "Set up two-factor authentication" : "Two-step verification"}
              </h1>
            </div>
          </div>

          <div className="mt-6">
            {!challenge ? (
              <div className="space-y-4">
                <p className="text-sm text-[var(--color-text-secondary)]">
                  This verification step has expired. Sign in again to receive a new challenge.
                </p>
                <motion.div whileHover={reduce ? undefined : { y: -1 }} whileTap={reduce ? undefined : { scale: 0.98 }} transition={SD_SPRING}>
                  <Link to="/admin/login" className="sd-btn sd-btn--primary sd-btn--block">Back to sign in</Link>
                </motion.div>
              </div>
            ) : mode === "enrollment" ? (
              <TwoFactorEnrollmentPanel
                challenge={challenge}
                onComplete={finish}
                onCancel={() => navigate("/admin/login", { replace: true })}
              />
            ) : (
              <TwoFactorChallengeForm
                accountType="staff"
                challenge={challenge}
                remember={state.remember}
                onVerified={finish}
                onCancel={() => navigate("/admin/login", { replace: true })}
              />
            )}
          </div>
        </div>
      </MotionPage>
    </AuthShell>
  );
}
