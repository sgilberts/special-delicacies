import { useState } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, CheckCircle2, ExternalLink, Globe2, RotateCcw, Save, Settings2, Wifi } from "lucide-react";
import api from "@/lib/api";
import { clearApiBaseUrlOverride, getApiBaseUrl, hasApiBaseUrlOverride, setApiBaseUrlOverride } from "@/lib/apiBaseUrl";

const links = [
  { href: "/admin/login", label: "Staff sign in", description: "Operations and administration access" },
  { href: "/account/login", label: "Customer sign in", description: "Customer, school and corporate accounts" },
  { href: "/admin/settings", label: "Restaurant settings", description: "Business settings after staff sign in" },
  { href: "https://sd-api.ihosteller.com/", label: "Backend host", description: "Laravel API host status", external: true },
];

export default function DeploymentSettingsPage() {
  const [baseUrl, setBaseUrl] = useState(getApiBaseUrl());
  const [activeUrl, setActiveUrl] = useState(getApiBaseUrl());
  const [usingOverride, setUsingOverride] = useState(hasApiBaseUrlOverride());
  const [status, setStatus] = useState<{ kind: "success" | "error"; message: string } | null>(null);
  const [checking, setChecking] = useState(false);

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

      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 sm:p-7">
        <h2 className="text-lg font-bold">Required backend hosting settings</h2>
        <p className="mt-2 text-sm leading-6 text-[var(--color-text-secondary)]">
          The browser setting above updates every frontend API link on this device. CORS and Laravel environment values live on the backend server and must be changed in its hosting `.env`; a web page cannot safely edit server secrets.
        </p>
        <pre className="mt-4 overflow-x-auto rounded-xl bg-[var(--color-bg-subtle,var(--color-background))] p-4 text-xs leading-6"><code>{"APP_URL=https://sd-api.ihosteller.com\nCORS_ALLOWED_ORIGINS=https://sd.ihosteller.com\nSANCTUM_STATEFUL_DOMAINS=sd.ihosteller.com,sd-api.ihosteller.com"}</code></pre>
        <p className="mt-3 text-xs text-[var(--color-text-secondary)]">After editing the backend `.env`, clear Laravel’s cached configuration, then upload the rebuilt frontend to the frontend document root.</p>
      </section>
    </main>
  );
}
