import { useState } from "react";
import { useNavigate, useLocation, Link } from "react-router-dom";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { z } from "zod";
import {
  Lock,
  Mail,
  Utensils,
  AlertCircle,
  Loader2,
  KeyRound,
  ShieldCheck,
  Users,
  ChefHat,
  Bike,
} from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { useToast } from "@/components/ui/useToast";
import type { ApiResponse, AuthUser } from "@/types/api";
import PasswordInput from "@/components/ui/PasswordInput";
import AuthShell from "@/components/auth/AuthShell";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";

const loginSchema = z.object({
  email: z.string().min(1, "Email address is required").email("Please enter a valid email address"),
  password: z.string().min(1, "Password is required"),
  remember: z.boolean().optional(),
});

type LoginFormValues = z.infer<typeof loginSchema>;

const ROLE_TILES = [
  { label: "Administrator", detail: "Full access", icon: ShieldCheck },
  { label: "Floor Staff", detail: "POS & tables", icon: Users },
  { label: "Kitchen Lead", detail: "KDS & prep", icon: ChefHat },
  { label: "Dispatch Hub", detail: "Rider logistics", icon: Bike },
];

export default function AdminLoginPage() {
  const { login } = useAuth();
  const { content } = useRestaurantContent();
  const navigate = useNavigate();
  const location = useLocation();
  const { success } = useToast();
  const [serverError, setServerError] = useState<string | null>(null);

  const from = (location.state as { from?: { pathname: string } })?.from?.pathname || "/admin";
  const brandName = content.restaurant_name || "Special Delicacies";
  const logoUrl = content.restaurant_logo ? assetUrl(content.restaurant_logo) : null;

  const {
    register,
    handleSubmit,
    formState: { errors, isSubmitting },
  } = useForm<LoginFormValues>({
    resolver: zodResolver(loginSchema),
    defaultValues: {
      email: "admin@special-delicacies.local",
      password: "",
      remember: false,
    },
  });

  const onSubmit = async (values: LoginFormValues) => {
    setServerError(null);
    try {
      const resp = await api.post<ApiResponse<{ token: string | null; user: AuthUser }>>("/auth/login", values);
      if (resp.data?.success && resp.data.data) {
        login(resp.data.data.token, resp.data.data.user);
        success(`Welcome back, ${resp.data.data.user.name}!`);
        navigate(from, { replace: true });
      } else {
        setServerError(resp.data?.message || "Authentication failed.");
      }
    } catch (err: unknown) {
      if (err && typeof err === "object" && "response" in err) {
        const axErr = err as { response?: { data?: { message?: string } } };
        setServerError(axErr.response?.data?.message || "Invalid credentials. Please verify your email and password.");
      } else {
        setServerError("Unable to connect to the authentication service. Please check your network.");
      }
    }
  };

  return (
    <AuthShell
      backTo="/"
      backLabel="Return to Website"
      brandName={brandName}
      brandLogo={content.restaurant_logo}
    >
      <div className="relative flex min-h-[calc(100vh-64px)] flex-col items-center justify-center px-4 py-8 sm:py-12">
        {/* Ambient culinary glows */}
        <span className="auth-glow -top-24 left-1/2 h-80 w-80 -translate-x-1/2 bg-[var(--color-primary)] opacity-15" aria-hidden="true" />
        <span className="auth-glow -bottom-16 -right-10 h-64 w-64 bg-[var(--color-highlight)] opacity-20" aria-hidden="true" />

        <div className="relative z-10 w-full max-w-[420px]">
          {/* Staff operations console */}
          <section className="auth-console p-6 sm:p-8">
            <span className="pointer-events-none absolute -right-16 -top-16 h-36 w-36 rounded-full bg-[var(--color-accent)] opacity-20 blur-xl" aria-hidden="true" />

            <div className="relative z-10 flex flex-col">
              <div className="mb-2 flex items-center justify-between gap-2">
                <span className="inline-flex items-center gap-1.5 rounded-full bg-white/10 px-3 py-1 text-[var(--color-highlight)]">
                  <Lock size={14} aria-hidden="true" />
                  <span className="auth-eyebrow">Staff Access</span>
                </span>
                <span className="flex items-center gap-1.5 text-[11px] font-semibold text-[var(--color-console-muted)]">
                  <span className="inline-block h-2 w-2 rounded-full bg-emerald-400" aria-hidden="true" />
                  Secure terminal
                </span>
              </div>

              <div className="mb-4 mt-1 flex items-center gap-3">
                {logoUrl ? (
                  <img
                    src={logoUrl}
                    alt=""
                    className="h-10 w-10 shrink-0 rounded-2xl border border-[var(--color-console-border)] bg-white/10 object-contain p-1"
                  />
                ) : (
                  <span className="grid h-10 w-10 shrink-0 place-items-center rounded-2xl bg-[image:var(--gradient-sunset-spice)] text-[var(--color-on-primary)] shadow-md">
                    <Utensils size={22} aria-hidden="true" />
                  </span>
                )}
                <div className="flex min-w-0 flex-col">
                  <span className="truncate text-lg font-bold leading-tight text-[var(--color-console-text)]" style={{ fontFamily: "var(--font-display)" }}>
                    {brandName}
                  </span>
                  <span className="text-xs font-semibold text-[var(--color-console-muted)]">Staff Operations Console</span>
                </div>
              </div>

              <h1 className="mb-1 text-[26px] font-extrabold leading-[34px] tracking-[-0.015em] text-[var(--color-console-text)] sm:text-[30px] sm:leading-[38px]">
                Sign in to the console
              </h1>
              <p className="mb-6 text-sm leading-relaxed text-[var(--color-console-muted)]">
                Internal management portal for kitchen, floor staff, logistics, and administrators.
              </p>

              {serverError && (
                <div
                  role="alert"
                  className="mb-4 flex items-start gap-2.5 rounded-2xl border border-[#ffb4ab]/30 bg-[#93000a]/30 p-3 text-[13px] text-[#ffdad6]"
                >
                  <span className="mt-0.5 grid h-7 w-7 shrink-0 place-items-center rounded-full bg-[#ba1a1a] text-white">
                    <AlertCircle size={16} aria-hidden="true" />
                  </span>
                  <span className="leading-snug">{serverError}</span>
                </div>
              )}

              <form onSubmit={handleSubmit(onSubmit)} className="space-y-4" noValidate>
                <div className="space-y-1.5">
                  <label htmlFor="email" className="auth-console-label">
                    Email address
                  </label>
                  <div className="relative flex items-center">
                    <Mail
                      size={20}
                      aria-hidden="true"
                      className="pointer-events-none absolute left-3.5 text-[var(--color-console-muted)]"
                    />
                    <input
                      id="email"
                      type="email"
                      autoComplete="email"
                      placeholder="admin@special-delicacies.local"
                      {...register("email")}
                      aria-invalid={!!errors.email}
                      aria-describedby={errors.email ? "email-error" : undefined}
                      className={`auth-console-field ${errors.email ? "auth-console-field--error" : ""}`}
                    />
                  </div>
                  {errors.email && (
                    <p id="email-error" className="text-xs text-[#ffb4ab]">
                      {errors.email.message}
                    </p>
                  )}
                </div>

                <div className="space-y-1.5">
                  <div className="flex items-center justify-between gap-3">
                    <label htmlFor="password" className="auth-console-label">
                      Password
                    </label>
                    <Link
                      to="/admin/password/forgot"
                      className="text-xs font-semibold text-[var(--color-highlight)] transition-colors hover:text-white"
                    >
                      Forgot password?
                    </Link>
                  </div>
                  <div className="relative flex items-center">
                    <Lock
                      size={20}
                      aria-hidden="true"
                      className="pointer-events-none absolute left-3.5 z-10 text-[var(--color-console-muted)]"
                    />
                    <PasswordInput
                      id="password"
                      autoComplete="current-password"
                      placeholder="Enter your operational secret"
                      {...register("password")}
                      aria-invalid={!!errors.password}
                      aria-describedby={errors.password ? "password-error" : undefined}
                      className={`auth-console-field ${errors.password ? "auth-console-field--error" : ""}`}
                    />
                  </div>
                  {errors.password && (
                    <p id="password-error" className="text-xs text-[#ffb4ab]">
                      {errors.password.message}
                    </p>
                  )}
                </div>

                <div className="flex items-center justify-between gap-3 pt-1">
                  <label className="flex min-h-11 cursor-pointer select-none items-center gap-2.5">
                    <input
                      type="checkbox"
                      {...register("remember")}
                      className="h-5 w-5 rounded-md border border-[var(--color-console-border)] accent-[var(--color-primary)]"
                    />
                    <span className="flex items-center gap-1.5 text-xs font-semibold text-[var(--color-console-muted)]">
                      <ShieldCheck size={16} aria-hidden="true" className="text-[var(--color-highlight)]" />
                      Remember this device
                    </span>
                  </label>
                  <span className="rounded-full bg-white/10 px-2 py-0.5 text-[11px] font-semibold text-[var(--color-console-muted)]">
                    Secure session
                  </span>
                </div>

                <div className="pt-2">
                  <button type="submit" disabled={isSubmitting} aria-busy={isSubmitting} className="auth-gradient-btn">
                    {isSubmitting ? (
                      <>
                        <Loader2 size={20} className="animate-spin" aria-hidden="true" />
                        <span>Verifying terminal security…</span>
                      </>
                    ) : (
                      <>
                        <KeyRound size={20} aria-hidden="true" />
                        <span>Sign In to Console</span>
                      </>
                    )}
                  </button>
                </div>
              </form>

              <p className="mt-5 flex items-center justify-center gap-1.5 text-center text-xs leading-snug text-[var(--color-console-muted)]">
                <Lock size={13} aria-hidden="true" />
                Authorised staff only. Contact an administrator if you need access.
              </p>
            </div>
          </section>

          {/* Informational role directory */}
          <div className="mt-4 grid grid-cols-2 gap-2">
            {ROLE_TILES.map((role) => (
              <div
                key={role.label}
                className="flex items-center gap-2.5 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)]/70 p-3 shadow-[var(--shadow-sm)] backdrop-blur-sm"
              >
                <span className="grid h-8 w-8 shrink-0 place-items-center rounded-xl bg-[var(--color-surface-secondary)] text-[var(--color-primary)]">
                  <role.icon size={18} aria-hidden="true" />
                </span>
                <span className="flex min-w-0 flex-col">
                  <span className="truncate text-xs font-bold text-[var(--color-text)]">{role.label}</span>
                  <span className="truncate text-[11px] text-[var(--color-text-secondary)]">{role.detail}</span>
                </span>
              </div>
            ))}
          </div>

          <p className="mt-6 text-center text-xs text-[var(--color-text-secondary)]">
            {brandName} Administration
          </p>
        </div>
      </div>
    </AuthShell>
  );
}
