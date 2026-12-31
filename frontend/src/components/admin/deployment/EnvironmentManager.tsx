import { useState } from "react";
import {
  AlertCircle, CheckCircle2, LoaderCircle, Pencil, Plus, Server, Trash2, Wifi,
} from "lucide-react";
import api from "@/lib/api";
import {
  Modal, StatusPill, buttonDanger, buttonPrimary, buttonSecondary, inputClass,
} from "@/components/inventory/InventoryUi";
import { AGENT_MODES, ENVIRONMENT_TYPES, type AgentMode, type DeploymentEnvironmentRecord } from "./types";

interface Props {
  environments: DeploymentEnvironmentRecord[];
  selectedId: number | null;
  onSelect: (id: number) => void;
  onChanged: () => Promise<void> | void;
  onNotice: (message: string) => void;
  onError: (message: string) => void;
}

interface EnvironmentForm {
  name: string;
  type: string;
  agent_mode: AgentMode;
  endpoint: string;
  agent_port: string;
  ssh_user: string;
  ssh_private_key: string;
  agent_token: string;
  project_dir: string;
  frontend_dir: string;
  backend_dir: string;
  branch: string;
  repository_url: string;
  is_active: boolean;
}

const EMPTY: EnvironmentForm = {
  name: "",
  type: "local_servbay",
  agent_mode: "http",
  endpoint: "",
  agent_port: "9443",
  ssh_user: "",
  ssh_private_key: "",
  agent_token: "",
  project_dir: "",
  frontend_dir: "frontend",
  backend_dir: "backend",
  branch: "main",
  repository_url: "",
  is_active: true,
};

const selectClass = inputClass;

/**
 * Register the hosts the manager may operate on. Each one keeps its own
 * directories and branch, because a ServBay machine, a shared-hosting account
 * and a VPS never share a layout.
 */
export default function EnvironmentManager({ environments, selectedId, onSelect, onChanged, onNotice, onError }: Props) {
  const [editing, setEditing] = useState<DeploymentEnvironmentRecord | "new" | null>(null);
  const [form, setForm] = useState<EnvironmentForm>(EMPTY);
  const [saving, setSaving] = useState(false);
  const [testing, setTesting] = useState<number | null>(null);
  const [testResult, setTestResult] = useState<{ ok: boolean; text: string } | null>(null);

  function open(record: DeploymentEnvironmentRecord | "new") {
    setTestResult(null);
    setEditing(record);
    if (record === "new") {
      setForm(EMPTY);
      return;
    }
    setForm({
      name: record.name,
      type: record.type,
      agent_mode: record.agent_mode,
      endpoint: record.endpoint ?? "",
      agent_port: record.agent_port ? String(record.agent_port) : "",
      ssh_user: record.ssh_user ?? "",
      ssh_private_key: "",
      agent_token: "",
      project_dir: record.project_dir,
      frontend_dir: record.frontend_dir ?? "",
      backend_dir: record.backend_dir ?? "",
      branch: record.branch,
      repository_url: record.repository_url ?? "",
      is_active: record.is_active,
    });
  }

  async function save() {
    setSaving(true);
    onError("");
    try {
      const body = {
        ...form,
        agent_port: form.agent_port === "" ? null : Number(form.agent_port),
        endpoint: form.endpoint === "" ? null : form.endpoint,
        ssh_user: form.ssh_user === "" ? null : form.ssh_user,
        ssh_private_key: form.ssh_private_key === "" ? null : form.ssh_private_key,
        agent_token: form.agent_token === "" ? null : form.agent_token,
        frontend_dir: form.frontend_dir === "" ? null : form.frontend_dir,
        backend_dir: form.backend_dir === "" ? null : form.backend_dir,
        repository_url: form.repository_url === "" ? null : form.repository_url,
      };
      const response = editing === "new"
        ? await api.post<{ message: string }>("/admin/deployment-environments", body)
        : await api.put<{ message: string }>(`/admin/deployment-environments/${(editing as DeploymentEnvironmentRecord).id}`, body);
      onNotice(response.data.message);
      setEditing(null);
      await onChanged();
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      onError(message || "The environment could not be saved.");
    } finally {
      setSaving(false);
    }
  }

  async function remove(record: DeploymentEnvironmentRecord) {
    onError("");
    try {
      const response = await api.delete<{ message: string }>(`/admin/deployment-environments/${record.id}`);
      onNotice(response.data.message);
      await onChanged();
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      onError(message || "The environment could not be removed.");
    }
  }

  async function test(record: DeploymentEnvironmentRecord) {
    setTesting(record.id);
    setTestResult(null);
    try {
      const response = await api.post<{
        message: string;
        data: { capabilities?: Record<string, boolean>; versions?: Record<string, string> };
      }>(`/admin/deployment-environments/${record.id}/test`);
      const versions = response.data.data.versions ?? {};
      const capabilities = Object.entries(response.data.data.capabilities ?? {})
        .map(([key, ok]) => `${key}: ${ok ? "ok" : "missing"}`)
        .join(" · ");
      setTestResult({
        ok: true,
        text: `${response.data.message}\n${Object.entries(versions).map(([key, value]) => `${key}: ${value}`).join("\n")}\n${capabilities}`,
      });
      await onChanged();
    } catch (err: unknown) {
      const response = (err as { response?: { data?: { message?: string } } })?.response;
      setTestResult({ ok: false, text: response?.data?.message || "The environment did not answer." });
    } finally {
      setTesting(null);
    }
  }

  return (
    <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xs">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex items-start gap-3">
          <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
            <Server size={18} aria-hidden="true" />
          </span>
          <div>
            <h3 className="text-base font-bold text-[var(--color-text)]">Environments</h3>
            <p className="text-xs text-[var(--color-text-secondary)]">
              Each environment names its own directories, branch and agent. Register as many as you deploy to.
            </p>
          </div>
        </div>
        <button type="button" className={buttonSecondary} onClick={() => open("new")}>
          <Plus size={15} aria-hidden="true" /> Add environment
        </button>
      </div>

      {testResult && (
        <pre
          role="status"
          className={`mt-4 max-h-52 overflow-auto whitespace-pre-wrap rounded-xl border p-3 text-xs ${testResult.ok ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300"}`}
        >
          {testResult.text}
        </pre>
      )}

      {environments.length === 0 ? (
        <p className="mt-4 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-sm text-[var(--color-text-secondary)]">
          No environments registered yet. Add your ServBay machine, staging server or production host to begin.
        </p>
      ) : (
        <ul className="mt-4 space-y-2">
          {environments.map((record) => (
            <li
              key={record.id}
              className={`rounded-xl border p-3 transition-colors ${record.id === selectedId ? "border-[var(--color-accent)] bg-[var(--accent-bg)]/40" : "border-[var(--color-border)]"}`}
            >
              <div className="flex flex-wrap items-start justify-between gap-2">
                <button type="button" className="min-w-0 text-left" onClick={() => onSelect(record.id)}>
                  <span className="flex flex-wrap items-center gap-2">
                    <span className="text-sm font-semibold text-[var(--color-text)]">{record.name}</span>
                    <StatusPill
                      label={record.connection_status === "connected" ? "Connected" : record.connection_status === "disconnected" ? "Disconnected" : "Not checked"}
                      tone={record.connection_status === "connected" ? "success" : record.connection_status === "disconnected" ? "danger" : "neutral"}
                    />
                    {!record.is_active && <StatusPill label="Inactive" tone="warning" />}
                  </span>
                  <span className="mt-1 block text-xs text-[var(--color-text-secondary)]">
                    {ENVIRONMENT_TYPES.find((type) => type.value === record.type)?.label ?? record.type}
                    {" · "}
                    {AGENT_MODES.find((mode) => mode.value === record.agent_mode)?.label ?? record.agent_mode}
                    {" · "}
                    {record.project_dir}
                  </span>
                  <span className="mt-1 block text-xs text-[var(--color-text-secondary)]">
                    Branch {record.branch}
                    {" · "}
                    {record.deployed_commit ? `deployed ${record.deployed_commit.slice(0, 7)}` : "no commit recorded"}
                    {record.last_sync_at ? ` · synced ${new Date(record.last_sync_at).toLocaleString()}` : ""}
                    {record.last_build_at ? ` · built ${new Date(record.last_build_at).toLocaleString()} (${record.last_build_status ?? "unknown"})` : ""}
                  </span>
                </button>
                <div className="flex shrink-0 items-center gap-1.5">
                  <button type="button" className={buttonSecondary} onClick={() => void test(record)} disabled={testing === record.id}>
                    {testing === record.id ? <LoaderCircle size={14} className="animate-spin" aria-hidden="true" /> : <Wifi size={14} aria-hidden="true" />}
                    Test
                  </button>
                  <button type="button" className={buttonSecondary} onClick={() => open(record)} aria-label={`Edit ${record.name}`}>
                    <Pencil size={14} aria-hidden="true" />
                  </button>
                  <button type="button" className={buttonDanger} onClick={() => void remove(record)} aria-label={`Remove ${record.name}`}>
                    <Trash2 size={14} aria-hidden="true" />
                  </button>
                </div>
              </div>
              {record.connection_detail && (
                <p className="mt-2 flex items-start gap-1.5 text-xs text-[var(--color-text-secondary)]">
                  {record.connection_status === "connected"
                    ? <CheckCircle2 size={13} className="mt-0.5 shrink-0" aria-hidden="true" />
                    : <AlertCircle size={13} className="mt-0.5 shrink-0" aria-hidden="true" />}
                  {record.connection_detail}
                </p>
              )}
            </li>
          ))}
        </ul>
      )}

      {editing && (
        <Modal
          title={editing === "new" ? "Add deployment environment" : `Edit ${editing.name}`}
          wide
          onClose={() => { if (!saving) setEditing(null); }}
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} disabled={saving} onClick={() => setEditing(null)}>Cancel</button>
              <button type="button" className={buttonPrimary} disabled={saving} onClick={() => void save()}>
                {saving ? "Saving…" : "Save environment"}
              </button>
            </div>
          }
        >
          <div className="grid gap-3 md:grid-cols-2">
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Environment name</span>
              <input value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} className={inputClass} placeholder="Local ServBay" />
            </label>
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Environment type</span>
              <select value={form.type} onChange={(event) => setForm({ ...form, type: event.target.value })} className={selectClass}>
                {ENVIRONMENT_TYPES.map((type) => <option key={type.value} value={type.value}>{type.label}</option>)}
              </select>
            </label>
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Deployment agent</span>
              <select value={form.agent_mode} onChange={(event) => setForm({ ...form, agent_mode: event.target.value as AgentMode })} className={selectClass}>
                {AGENT_MODES.map((mode) => <option key={mode.value} value={mode.value}>{mode.label}</option>)}
              </select>
            </label>
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Deployment branch</span>
              <input value={form.branch} onChange={(event) => setForm({ ...form, branch: event.target.value })} className={inputClass} />
            </label>
            <label className="block md:col-span-2">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                {form.agent_mode === "http" ? "Agent URL (https://host:port)" : form.agent_mode === "ssh" ? "SSH host or IP" : "Host label (optional)"}
              </span>
              <input value={form.endpoint} onChange={(event) => setForm({ ...form, endpoint: event.target.value })} className={inputClass} placeholder={form.agent_mode === "http" ? "https://servbay.local:9443" : form.agent_mode === "ssh" ? "vps.example.com" : "This server"} autoComplete="off" />
            </label>
            {form.agent_mode === "ssh" && (
              <>
                <label className="block">
                  <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">SSH port</span>
                  <input value={form.agent_port} onChange={(event) => setForm({ ...form, agent_port: event.target.value })} className={inputClass} inputMode="numeric" />
                </label>
                <label className="block">
                  <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">SSH user</span>
                  <input value={form.ssh_user} onChange={(event) => setForm({ ...form, ssh_user: event.target.value })} className={inputClass} autoComplete="off" />
                </label>
                <label className="block md:col-span-2">
                  <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                    Private key (OpenSSH) {editing !== "new" && (editing as DeploymentEnvironmentRecord).ssh_key_configured ? "— stored, leave blank to keep" : ""}
                  </span>
                  <textarea value={form.ssh_private_key} onChange={(event) => setForm({ ...form, ssh_private_key: event.target.value })} className={`${inputClass} min-h-24 font-mono text-xs`} placeholder="-----BEGIN OPENSSH PRIVATE KEY-----" spellCheck={false} />
                </label>
              </>
            )}
            {form.agent_mode === "http" && (
              <label className="block md:col-span-2">
                <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Agent secret {editing !== "new" && (editing as DeploymentEnvironmentRecord).agent_token_configured ? "— stored, leave blank to keep" : ""}
                </span>
                <input type="password" value={form.agent_token} onChange={(event) => setForm({ ...form, agent_token: event.target.value })} className={inputClass} autoComplete="new-password" spellCheck={false} />
              </label>
            )}
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Project directory</span>
              <input value={form.project_dir} onChange={(event) => setForm({ ...form, project_dir: event.target.value })} className={inputClass} placeholder="C:\\ServBay\\www\\special-delicacies" autoComplete="off" />
            </label>
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Repository URL (optional)</span>
              <input value={form.repository_url} onChange={(event) => setForm({ ...form, repository_url: event.target.value })} className={inputClass} placeholder="Uses the GitHub connection" autoComplete="off" />
            </label>
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Frontend directory</span>
              <input value={form.frontend_dir} onChange={(event) => setForm({ ...form, frontend_dir: event.target.value })} className={inputClass} placeholder="frontend" autoComplete="off" />
            </label>
            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Backend directory</span>
              <input value={form.backend_dir} onChange={(event) => setForm({ ...form, backend_dir: event.target.value })} className={inputClass} placeholder="backend" autoComplete="off" />
            </label>
            <label className="flex items-center gap-2 text-sm text-[var(--color-text)] md:col-span-2">
              <input type="checkbox" checked={form.is_active} onChange={(event) => setForm({ ...form, is_active: event.target.checked })} />
              Active — available for synchronisation and builds
            </label>
          </div>
        </Modal>
      )}
    </section>
  );
}
