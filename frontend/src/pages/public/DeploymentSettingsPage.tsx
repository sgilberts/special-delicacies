import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, CheckCircle2, ExternalLink, Globe2, RotateCcw, Save, Settings2, Wifi, Wrench } from "lucide-react";
import api from "@/lib/api";
import ArtisanActionDialog from "@/components/admin/deployment/ArtisanActionDialog";
import { clearApiBaseUrlOverride, getApiBaseUrl, hasApiBaseUrlOverride, setApiBaseUrlOverride } from "@/lib/apiBaseUrl";

const links = [
  { href: "/admin/login", label: "Staff sign in", description: "Operations and administration access" },
  { href: "/account/login", label: "Customer sign in", description: "Customer, school and corporate accounts" },
  { href: "/admin/settings", label: "Restaurant settings", description: "Business settings after staff sign in" },
  { href: "https://sd-api.ihosteller.com/", label: "Backend host", description: "Laravel API host status", external: true },
];

const artisanActions = [
  { key: "optimize-clear", label: "Optimize clear", command: "php artisan optimize:clear", confirmation: "CLEAR CACHES", detail: "Clears Laravel's cached configuration, routes, events and compiled views." },
  { key: "storage-link", label: "Create storage link", command: "php artisan storage:link", confirmation: "CREATE STORAGE LINK", detail: "Creates the public/storage symlink so uploaded files can be served." },
  { key: "migrate", label: "Migrate all tables", command: "php artisan migrate --force", confirmation: "RUN MIGRATIONS", detail: "Runs pending forward migrations. It does not roll back or drop existing tables." },
  { key: "migrate-plain", label: "Migrate (no force)", command: "php artisan migrate", confirmation: "RUN MIGRATIONS", detail: "Runs pending migrations exactly like `php artisan migrate`. Laravel blocks it in production without --force, so use it for staging or local environments." },
  { key: "seed", label: "Run all seeders", command: "php artisan db:seed --force", confirmation: "RUN ALL SEEDERS", detail: "Runs DatabaseSeeder, including role/settings and initial staff seeders. Missing starter accounts may be created with random passwords." },
] as const;

const hostingDefaults = {
  app_url: "https://sd-api.ihosteller.com",
  cors_allowed_origins: "https://sd.ihosteller.com",
  sanctum_stateful_domains: "sd.ihosteller.com,sd-api.ihosteller.com",
};

type HostingSettings = typeof hostingDefaults;

export default function DeploymentSettingsPage() {
  const [baseUrl, setBaseUrl] = useState(getApiBaseUrl());
  const [activeUrl, setActiveUrl] = useState(getApiBaseUrl());
  const [usingOverride, setUsingOverride] = useState(hasApiBaseUrlOverride());
  const [status, setStatus] = useState<{ kind: "success" | "error"; message: string } | null>(null);
  const [checking, setChecking] = useState(false);
  const [runningAction, setRunningAction] = useState<string | null>(null);
  const [commandResult, setCommandResult] = useState<{ kind: "success" | "error"; title: string; output: string } | null>(null);
  const [pendingAction, setPendingAction] = useState<(typeof artisanActions)[number] | null>(null);
  const [hosting, setHosting] = useState<HostingSettings>(hostingDefaults);
  const [savingHosting, setSavingHosting] = useState(false);
  const [hostingStatus, setHostingStatus] = useState<{ kind: "success" | "error"; message: string } | null>(null);

  useEffect(() => {
    let cancelled = false;
    api
      .get<{ data: Partial<HostingSettings> }>("/admin/deployment-settings")
      .then((response) => {
        if (!cancelled) setHosting({ ...hostingDefaults, ...response.data.data });
      })
      .catch(() => {
        // Signed-out visitors keep the deployment defaults until they sign in.
      });
    return () => {
      cancelled = true;
    };
  }, []);

  async function saveHostingSettings() {
    setSavingHosting(true);
    setHostingStatus(null);
    try {
      const response = await api.put<{ message: string; data?: Partial<HostingSettings> }>("/admin/deployment-settings", hosting);
      setHosting((current) => ({ ...current, ...response.data.data }));
      setHostingStatus({ kind: "success", message: response.data.message });
    } catch (error) {
      const response = (error as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } }).response;
      const firstValidationError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined;
      setHostingStatus({
        kind: "error",
        message:
          response?.status === 401 || response?.status === 403
            ? "Sign in with a super administrator account to update these values."
            : firstValidationError ?? response?.data?.message ?? "Could not save the backend URLs. Check the backend connection.",
      });
    } finally {
      setSavingHosting(false);
    }
  }

  async function saveAndCheck() {
    try {
      const normalized = setApiBaseUrlOverride(baseUrl);
      setBaseUrl(normalized);
      setActiveUrl(normalized);
      setUsingOverride(true);
      setStatus(null);
      setChecking(true);
      await api.get("/delivery-zones");
      setStatus({ kind: "success", message: "The frontend can reach the API. Try signing in again." });
    } catch (error) {
      const response = (error as { response?: { status?: number; data?: { message?: string } } }).response;
      const message = response?.data?.message;
      setStatus({
        kind: "error",
        message: response
          ? `The API responded with ${response.status ?? "an error"}${message ? `: ${message}` : "."}`
          : "The browser could not reach the API. Check CORS_ALLOWED_ORIGINS in the backend .env and clear Laravel's config cache.",
      });
    } finally {
      setChecking(false);
    }
  }

  function resetToDeploymentDefault() {
    clearApiBaseUrlOverride();
    const next = getApiBaseUrl();
    setBaseUrl(next);
    setActiveUrl(next);
    setUsingOverride(false);
    setStatus(null);
  }

  function requestArtisanAction(action: (typeof artisanActions)[number]) {
    setCommandResult(null);
    setPendingAction(action);
  }

  async function runArtisanAction(action: (typeof artisanActions)[number], confirmation: string) {
    setRunningAction(action.key);
    setCommandResult(null);
    try {
      const response = await api.post<{
        success: boolean;
        message: string;
        data?: { command: string; output: string };
      }>(`/admin/deployment-actions/${action.key}`, { confirmation });
      setCommandResult({
        kind: "success",
        title: response.data.message,
        output: response.data.data?.output ?? "Command completed.",
      });
    } catch (error) {
      const response = (error as { response?: { status?: number; data?: { message?: string; data?: { output?: string } } } }).response;
      const status = response?.status;
      setCommandResult({
        kind: "error",
        title:
          status === 429
            ? "That action was run too many times. Wait a minute and try again."
            : status === 401 || status === 403
              ? "Sign in with a super administrator account to run backend commands."
              : response?.data?.message ?? "Could not run the command. Check the backend connection and try again.",
        output: response?.data?.data?.output ?? "",
      });
    } finally {
      setRunningAction(null);
      setPendingAction(null);
    }
  }

  return (
    <main className="sd-container max-w-5xl py-10 sm:py-14">
      <Link to="/" className="mb-6 inline-flex items-center gap-2 text-sm font-semibold text-[var(--color-accent)] no-underline">
        <ArrowLeft size={16} aria-hidden="true" /> Back to the website
      </Link>

      <header className="mb-8">
        <p className="mb-2 text-xs font-bold uppercase tracking-[0.18em] text-[var(--color-accent)]">Deployment control panel</p>
        <h1 className="sd-headline-xl">Connection &amp; settings links</h1>
        <p className="mt-3 max-w-3xl text-sm leading-6 text-[var(--color-text-secondary)]">
          Set the backend URL once for this browser. Staff and customer sign in, API requests, uploaded files and realtime authorization all use this shared connection.
        </p>
      </header>

      <section className="sd-panel mb-6 p-5 sm:p-7">
        <div className="mb-5 flex items-start gap-3">
          <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]"><Globe2 size={19} /></span>
          <div>
            <h2 className="text-lg font-bold">Backend API base URL</h2>
            <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Enter the backend host or its full `/api/v1` address.</p>
          </div>
        </div>
        <label className="sd-field">
          <span className="sd-field-label">API URL</span>
          <input
            value={baseUrl}
            onChange={(event) => setBaseUrl(event.target.value)}
            placeholder="https://sd-api.ihosteller.com/api/v1"
            autoCapitalize="none"
            autoCorrect="off"
            spellCheck={false}
            className="sd-input font-mono text-sm"
          />
        </label>
        <div className="mt-4 flex flex-wrap gap-3">
          <button type="button" onClick={saveAndCheck} disabled={checking} className="sd-btn sd-btn--primary">
            {checking ? <Wifi size={16} className="animate-pulse" /> : <Save size={16} />}
            {checking ? "Checking connection…" : "Save and test"}
          </button>
          <button type="button" onClick={resetToDeploymentDefault} className="sd-btn sd-btn--secondary">
            <RotateCcw size={16} /> Reset to deployment default
          </button>
        </div>
        {status && (
          <p role="status" className={`mt-4 rounded-xl border p-4 text-sm ${status.kind === "success" ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-800 dark:text-emerald-200" : "border-rose-500/30 bg-rose-500/10 text-rose-800 dark:text-rose-200"}`}>
            {status.kind === "success" && <CheckCircle2 size={16} className="mr-2 inline" />}{status.message}
          </p>
        )}
        <p className="mt-4 break-all text-xs text-[var(--color-text-secondary)]">Active API: <code>{activeUrl}</code>{usingOverride ? " · saved in this browser" : " · deployment default"}</p>
      </section>

      <section className="sd-panel mb-6 p-5 sm:p-7">
        <div className="mb-4 flex items-center gap-3">
          <span className="grid h-10 w-10 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]"><Settings2 size={19} /></span>
          <div><h2 className="text-lg font-bold">All settings links</h2><p className="text-sm text-[var(--color-text-secondary)]">Open the relevant portal or application settings.</p></div>
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          {links.map((item) => (
            <a key={item.href} href={item.href} target={item.external ? "_blank" : undefined} rel={item.external ? "noreferrer" : undefined} className="group rounded-xl border border-[var(--color-border)] p-4 no-underline transition hover:border-[var(--color-accent)]">
              <span className="flex items-center justify-between gap-2 font-semibold text-[var(--color-text)]">{item.label}{item.external && <ExternalLink size={14} />}</span>
              <span className="mt-1 block text-xs text-[var(--color-text-secondary)]">{item.description}</span>
            </a>
          ))}
        </div>
      </section>

      <section className="sd-panel mb-6 p-5 sm:p-7">
        <div className="mb-2 flex items-center gap-3">
          <span className="grid h-10 w-10 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]"><Wrench size={19} /></span>
          <div>
            <h2 className="text-lg font-bold">Backend Artisan actions</h2>
            <p className="text-sm text-[var(--color-text-secondary)]">Runs commands on the API server. Sign in as a super administrator first.</p>
          </div>
        </div>
        <p className="mb-5 text-xs leading-5 text-[var(--color-text-secondary)]">Each action requires typing its confirmation phrase. Migrations only apply pending migrations; seeders may create starter users if they do not already exist.</p>
        <div className="grid gap-3 sm:grid-cols-2">
          {artisanActions.map((action) => (
            <article key={action.key} className="rounded-xl border border-[var(--color-border)] p-4">
              <h3 className="font-semibold">{action.label}</h3>
              <code className="mt-1 block break-all text-xs text-[var(--color-accent)]">{action.command}</code>
              <p className="mt-2 min-h-10 text-xs leading-5 text-[var(--color-text-secondary)]">{action.detail}</p>
              <button
                type="button"
                onClick={() => requestArtisanAction(action)}
                disabled={runningAction !== null}
                className="sd-btn sd-btn--secondary mt-3 min-h-10 disabled:opacity-60"
              >
                {runningAction === action.key ? <Wifi size={15} className="animate-pulse" /> : <Wrench size={15} />}
                {runningAction === action.key ? "Running…" : `Run ${action.label.replace(/^Run /, "")}`}
              </button>
            </article>
          ))}
        </div>
        {commandResult && (
          <div role="status" className={`mt-5 rounded-xl border p-4 ${commandResult.kind === "success" ? "border-emerald-500/30 bg-emerald-500/10" : "border-rose-500/30 bg-rose-500/10"}`}>
            <p className="text-sm font-semibold">{commandResult.title}</p>
            {commandResult.output && <pre className="mt-3 max-h-72 overflow-auto whitespace-pre-wrap break-words text-xs leading-5">{commandResult.output}</pre>}
          </div>
        )}
      </section>

      {pendingAction && (
        <ArtisanActionDialog
          action={pendingAction}
          running={runningAction === pendingAction.key}
          onClose={() => setPendingAction(null)}
          onConfirm={(confirmation) => void runArtisanAction(pendingAction, confirmation)}
        />
      )}

      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 sm:p-7">
        <h2 className="text-lg font-bold">Required backend hosting settings</h2>
        <p className="mt-2 text-sm leading-6 text-[var(--color-text-secondary)]">
          The browser setting above updates every frontend API link on this device. These hosting URLs are written to the backend server’s `.env`; saving requires a super administrator sign in, and Laravel’s cached configuration is cleared automatically.
        </p>
        <div className="mt-5 grid gap-4">
          <label className="sd-field">
            <span className="sd-field-label">APP_URL</span>
            <input
              value={hosting.app_url}
              onChange={(event) => setHosting((current) => ({ ...current, app_url: event.target.value }))}
              placeholder="https://sd-api.ihosteller.com"
              autoCapitalize="none"
              autoCorrect="off"
              spellCheck={false}
              className="sd-input font-mono text-sm"
            />
          </label>
          <label className="sd-field">
            <span className="sd-field-label">CORS_ALLOWED_ORIGINS</span>
            <input
              value={hosting.cors_allowed_origins}
              onChange={(event) => setHosting((current) => ({ ...current, cors_allowed_origins: event.target.value }))}
              placeholder="https://sd.ihosteller.com,https://sd-api.ihosteller.com"
              autoCapitalize="none"
              autoCorrect="off"
              spellCheck={false}
              className="sd-input font-mono text-sm"
            />
            <span className="mt-1 text-xs text-[var(--color-text-secondary)]">Comma-separated http(s) origins allowed to call the API.</span>
          </label>
          <label className="sd-field">
            <span className="sd-field-label">SANCTUM_STATEFUL_DOMAINS</span>
            <input
              value={hosting.sanctum_stateful_domains}
              onChange={(event) => setHosting((current) => ({ ...current, sanctum_stateful_domains: event.target.value }))}
              placeholder="sd.ihosteller.com,sd-api.ihosteller.com"
              autoCapitalize="none"
              autoCorrect="off"
              spellCheck={false}
              className="sd-input font-mono text-sm"
            />
            <span className="mt-1 text-xs text-[var(--color-text-secondary)]">Comma-separated host[:port] entries that share the session cookie.</span>
          </label>
        </div>
        <div className="mt-4 flex flex-wrap gap-3">
          <button type="button" onClick={() => void saveHostingSettings()} disabled={savingHosting} className="sd-btn sd-btn--primary">
            {savingHosting ? <Wifi size={16} className="animate-pulse" /> : <Save size={16} />}
            {savingHosting ? "Saving…" : "Save hosting URLs"}
          </button>
          <button type="button" onClick={() => { setHosting(hostingDefaults); setHostingStatus(null); }} className="sd-btn sd-btn--secondary">
            <RotateCcw size={16} /> Reset to suggested values
          </button>
        </div>
        {hostingStatus && (
          <p role="status" className={`mt-4 rounded-xl border p-4 text-sm ${hostingStatus.kind === "success" ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-800 dark:text-emerald-200" : "border-rose-500/30 bg-rose-500/10 text-rose-800 dark:text-rose-200"}`}>
            {hostingStatus.kind === "success" && <CheckCircle2 size={16} className="mr-2 inline" />}{hostingStatus.message}
          </p>
        )}
        <p className="mt-3 text-xs text-[var(--color-text-secondary)]">After saving, upload the rebuilt frontend to the frontend document root.</p>
      </section>
    </main>
  );
}
