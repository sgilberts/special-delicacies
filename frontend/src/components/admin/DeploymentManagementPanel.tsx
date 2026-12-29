import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { AlertCircle, CheckCircle2, Database, ExternalLink, LoaderCircle, Rocket, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import Tooltip from "@/components/ui/Tooltip";
import { DEPLOYMENT_AVAILABILITY_EVENT, DEPLOYMENT_ROUTE } from "@/lib/deploymentVisibility";

interface ManagementState {
  enabled: boolean;
  initialized: boolean;
  initialized_at: string | null;
}

/**
 * The Deployment Management switch, shown on the normal Settings page.
 *
 * It is deliberately outside the deployment page: switching the feature off
 * hides that page, so the control that brings it back must live somewhere the
 * administrator always reaches.
 */
export default function DeploymentManagementPanel() {
  const { user } = useAuth();
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;

  const [state, setState] = useState<ManagementState | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  const load = useCallback(async () => {
    try {
      const response = await api.get<{ data: ManagementState }>("/admin/deployment-management");
      setState(response.data.data);
      setError("");
    } catch {
      setError("Deployment Management could not be loaded.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    if (isSuperAdmin) void load();
  }, [isSuperAdmin, load]);

  if (!isSuperAdmin) return null;

  async function toggle(enabled: boolean) {
    setSaving(true);
    setError("");
    setNotice("");
    try {
      const response = await api.put<{ message: string; data: ManagementState }>("/admin/deployment-management", { enabled });
      setState((current) => ({ ...(current ?? { initialized_at: null }), ...response.data.data }));
      setNotice(response.data.message);
      window.dispatchEvent(new Event(DEPLOYMENT_AVAILABILITY_EVENT));
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "The setting could not be saved.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xs space-y-4">
      <div className="flex items-start gap-3">
        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
          <Rocket size={18} aria-hidden="true" />
        </span>
        <div className="min-w-0">
          <h2 className="text-base font-bold text-[var(--color-text)]">Deployment Management</h2>
          <p className="text-xs text-[var(--color-text-secondary)]">
            Show the deployment page — migration status, pending migrations, approved seeders and hosting URLs — to
            Super Administrators. Initial installation never needs this switch; it runs on the server console.
          </p>
        </div>
      </div>

      {error && (
        <p role="alert" className="flex items-start gap-2 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">
          <AlertCircle size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> {error}
        </p>
      )}
      {notice && (
        <p role="status" className="flex items-start gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-700 dark:text-emerald-300">
          <CheckCircle2 size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> {notice}
        </p>
      )}

      {loading || !state ? (
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
          <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Loading deployment state…
        </p>
      ) : (
        <>
          <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
            <div className="min-w-0">
              <p className="text-sm font-semibold text-[var(--color-text)]">
                {state.enabled ? "Deployment page enabled" : "Deployment page disabled"}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {state.initialized
                  ? `Deployment initialised ${state.initialized_at ? new Date(state.initialized_at).toLocaleString() : ""}.`
                  : "This application has not been initialised yet. Run the installer on the server first."}
              </p>
            </div>
            <div className="flex items-center gap-2">
              {state.enabled && (
                <Tooltip label="Open the deployment page">
                  <Link to={DEPLOYMENT_ROUTE} className="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-[var(--color-border)] px-3 text-xs font-semibold text-[var(--color-text)] no-underline">
                    Open <ExternalLink size={13} aria-hidden="true" />
                  </Link>
                </Tooltip>
              )}
              <button
                type="button"
                role="switch"
                aria-checked={state.enabled}
                aria-label="Deployment Management"
                disabled={saving}
                onClick={() => void toggle(!state.enabled)}
                className={`relative inline-flex h-7 w-12 shrink-0 items-center rounded-full border transition-colors disabled:opacity-50 ${
                  state.enabled
                    ? "border-[var(--color-accent)] bg-[var(--color-accent)]"
                    : "border-[var(--color-border)] bg-[var(--color-surface-secondary)]"
                }`}
              >
                <span
                  className={`inline-block h-5 w-5 transform rounded-full bg-white shadow transition-transform ${
                    state.enabled ? "translate-x-6" : "translate-x-1"
                  }`}
                />
              </button>
            </div>
          </div>

          <div className="grid gap-2 text-xs text-[var(--color-text-secondary)] sm:grid-cols-2">
            <p className="flex items-start gap-2">
              <ShieldCheck size={14} className="mt-0.5 shrink-0" aria-hidden="true" />
              While disabled, the deployment page and its API answer 404 even for a Super Administrator.
            </p>
            <p className="flex items-start gap-2">
              <Database size={14} className="mt-0.5 shrink-0" aria-hidden="true" />
              Migrations apply pending changes only; no reset, refresh or wipe command is ever offered.
            </p>
          </div>
        </>
      )}
    </section>
  );
}
