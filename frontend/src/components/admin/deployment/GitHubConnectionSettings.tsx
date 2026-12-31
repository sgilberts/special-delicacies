import { useEffect, useState } from "react";
import { AlertCircle, CheckCircle2, GitBranch, KeyRound, LoaderCircle, Save } from "lucide-react";
import api from "@/lib/api";
import { buttonPrimary, inputClass } from "@/components/inventory/InventoryUi";
import type { GitHubSettings } from "./types";

interface Props {
  settings: GitHubSettings;
  onSaved: (settings: GitHubSettings) => void;
  onNotice: (message: string) => void;
  onError: (message: string) => void;
}

/**
 * Repository coordinates and the credential.
 *
 * The token is write-only: the form never receives it back, only whether one
 * is stored and whether it came from the panel or the server environment.
 */
export default function GitHubConnectionSettings({ settings, onSaved, onNotice, onError }: Props) {
  const [form, setForm] = useState({
    repository_owner: settings.repository_owner,
    repository_name: settings.repository_name,
    repository_url: settings.repository_url,
    branch: settings.branch,
    auth_method: settings.auth_method,
    token: "",
    clear_token: false,
  });
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    setForm((current) => ({
      ...current,
      repository_owner: settings.repository_owner,
      repository_name: settings.repository_name,
      repository_url: settings.repository_url,
      branch: settings.branch,
      auth_method: settings.auth_method,
    }));
  }, [settings]);

  async function save() {
    setSaving(true);
    onError("");
    try {
      const response = await api.put<{ message: string; data: GitHubSettings }>("/admin/deployment-github", {
        repository_owner: form.repository_owner,
        repository_name: form.repository_name,
        repository_url: form.repository_url,
        branch: form.branch,
        auth_method: form.auth_method,
        token: form.token.trim() === "" ? null : form.token,
        clear_token: form.clear_token,
      });
      onSaved(response.data.data);
      setForm((current) => ({ ...current, token: "", clear_token: false }));
      onNotice(response.data.message);
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      onError(message || "The GitHub connection settings could not be saved.");
    } finally {
      setSaving(false);
    }
  }

  return (
    <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xs">
      <div className="flex items-start gap-3">
        <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
          <GitBranch size={18} aria-hidden="true" />
        </span>
        <div className="min-w-0">
          <h3 className="text-base font-bold text-[var(--color-text)]">GitHub connection</h3>
          <p className="text-xs text-[var(--color-text-secondary)]">
            The repository, branch and credential every environment synchronises with. Use a fine-grained access token
            with read access to contents and metadata (or <strong>read and write</strong> access to Contents to commit
            and push from this page); the value is encrypted on the server and never shown again.
          </p>
        </div>
      </div>

      <div className="mt-4 grid gap-3 md:grid-cols-2">
        <label className="block">
          <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Repository owner</span>
          <input value={form.repository_owner} onChange={(event) => setForm({ ...form, repository_owner: event.target.value })} className={inputClass} autoComplete="off" />
        </label>
        <label className="block">
          <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Repository name</span>
          <input value={form.repository_name} onChange={(event) => setForm({ ...form, repository_name: event.target.value })} className={inputClass} autoComplete="off" />
        </label>
        <label className="block md:col-span-2">
          <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Repository URL</span>
          <input value={form.repository_url} onChange={(event) => setForm({ ...form, repository_url: event.target.value })} className={inputClass} autoComplete="off" />
        </label>
        <label className="block">
          <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Deployment branch</span>
          <input value={form.branch} onChange={(event) => setForm({ ...form, branch: event.target.value })} className={inputClass} autoComplete="off" />
        </label>
        <label className="block">
          <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Authentication method</span>
          <select value={form.auth_method} onChange={(event) => setForm({ ...form, auth_method: event.target.value as "token" | "none" })} className={inputClass}>
            <option value="token">Fine-grained personal access token</option>
            <option value="none">No credential (public repository)</option>
          </select>
        </label>
        <label className="block md:col-span-2">
          <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Access token {settings.token_configured ? "(stored — leave blank to keep it)" : "(not stored)"}
          </span>
          <input
            type="password"
            value={form.token}
            onChange={(event) => setForm({ ...form, token: event.target.value })}
            className={inputClass}
            placeholder={settings.token_configured ? "••••••••••••" : "github_pat_..."}
            autoComplete="new-password"
            spellCheck={false}
          />
        </label>
      </div>

      <div className="mt-3 flex flex-wrap items-center gap-3 text-xs text-[var(--color-text-secondary)]">
        <span className="inline-flex items-center gap-1.5">
          <KeyRound size={13} aria-hidden="true" />
          {settings.credential_configured
            ? `Credential in use: ${settings.token_source === "environment" ? "server environment variable" : "saved in the panel"}`
            : "No credential configured"}
        </span>
        {settings.token_configured && (
          <label className="inline-flex items-center gap-1.5">
            <input type="checkbox" checked={form.clear_token} onChange={(event) => setForm({ ...form, clear_token: event.target.checked })} />
            Remove the stored token
          </label>
        )}
      </div>

      {settings.last_test_message && (
        <p
          role="status"
          className={`mt-3 flex items-start gap-2 rounded-xl border p-3 text-sm ${settings.last_test_ok ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-amber-500/30 bg-amber-500/10 text-amber-800 dark:text-amber-300"}`}
        >
          {settings.last_test_ok ? <CheckCircle2 size={15} className="mt-0.5 shrink-0" aria-hidden="true" /> : <AlertCircle size={15} className="mt-0.5 shrink-0" aria-hidden="true" />}
          <span>
            {settings.last_test_message}
            {settings.last_tested_at ? ` (checked ${new Date(settings.last_tested_at).toLocaleString()})` : ""}
          </span>
        </p>
      )}

      <div className="mt-4 flex justify-end">
        <button type="button" className={buttonPrimary} onClick={() => void save()} disabled={saving}>
          {saving ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : <Save size={15} aria-hidden="true" />}
          {saving ? "Saving…" : "Save connection"}
        </button>
      </div>
    </section>
  );
}
