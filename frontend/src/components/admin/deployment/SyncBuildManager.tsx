import { useCallback, useEffect, useState } from "react";
import {
  AlertCircle, CheckCircle2, DownloadCloud, FileDiff, GitBranch, GitCommitHorizontal,
  History, LoaderCircle, PackageCheck, RefreshCw, Rocket, Terminal, UploadCloud, Wifi,
} from "lucide-react";
import api from "@/lib/api";
import {
  Modal, Panel, StatusPill, buttonPrimary, buttonSecondary, inputClass,
} from "@/components/inventory/InventoryUi";
import EnvironmentManager from "./EnvironmentManager";
import GitHubConnectionSettings from "./GitHubConnectionSettings";
import { streamOperation } from "./streamOperation";
import type {
  BuildReport, BuildScope, DeploymentEnvironmentRecord, GitHubSettings, RepositoryStatus, RunRecord,
} from "./types";

const SCOPES: Array<{ value: BuildScope; label: string; hint: string }> = [
  { value: "frontend", label: "Frontend", hint: "Install from the lockfile and build the production assets." },
  { value: "backend", label: "Backend", hint: "Install Composer dependencies, validate the configuration and boot the application." },
  { value: "full", label: "Full application", hint: "Frontend assets and the backend checks, reported together." },
];

interface Pending {
  mode: "sync" | "push" | "build";
  scope: BuildScope;
  snapshot: boolean;
}

const short = (sha: string | null | undefined) => (sha ? sha.slice(0, 7) : "—");

/**
 * GitHub Sync & Build Manager.
 *
 * Reads the connection, the environments and the change set, then runs the two
 * primary operations — pull the latest changes and build the application — with
 * a typed confirmation. Each run is streamed line by line and written to the
 * deployment history, so the log survives a page reload.
 */
export default function SyncBuildManager() {
  const [settings, setSettings] = useState<GitHubSettings | null>(null);
  const [environments, setEnvironments] = useState<DeploymentEnvironmentRecord[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [status, setStatus] = useState<RepositoryStatus | null>(null);
  const [history, setHistory] = useState<RunRecord[]>([]);
  const [loading, setLoading] = useState(true);
  const [statusLoading, setStatusLoading] = useState(false);
  const [testing, setTesting] = useState(false);
  const [running, setRunning] = useState<"sync" | "push" | "build" | null>(null);
  const [log, setLog] = useState<string[]>([]);
  const [report, setReport] = useState<BuildReport | null>(null);
  const [result, setResult] = useState<{ ok: boolean; text: string } | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [pending, setPending] = useState<Pending | null>(null);
  const [confirmation, setConfirmation] = useState("");
  const [commitMessage, setCommitMessage] = useState("");

  const selected = environments.find((environment) => environment.id === selectedId) ?? null;

  const loadEnvironments = useCallback(async (): Promise<DeploymentEnvironmentRecord[]> => {
    const response = await api.get<{ data: DeploymentEnvironmentRecord[] }>("/admin/deployment-environments");
    const list = response.data.data ?? [];
    setEnvironments(list);
    setSelectedId((current) => {
      if (current !== null && list.some((environment) => environment.id === current)) return current;
      return list.find((environment) => environment.is_active)?.id ?? list[0]?.id ?? null;
    });
    return list;
  }, []);

  const loadStatus = useCallback(async (environmentId: number, refresh: boolean) => {
    setStatusLoading(true);
    try {
      const response = await api.get<{ data: RepositoryStatus; message: string }>("/admin/deployment-github/status", {
        params: { environment_id: environmentId, refresh: refresh ? 1 : 0 },
      });
      setStatus(response.data.data);
      if (!response.data.data.connection.ok) {
        setError(response.data.data.connection.message);
      }
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setStatus(null);
      setError(message || "The repository status could not be read for this environment.");
    } finally {
      setStatusLoading(false);
    }
  }, []);

  const loadHistory = useCallback(async (environmentId: number | null) => {
    try {
      const response = await api.get<{ data: RunRecord[] }>("/admin/deployment-runs/history", {
        params: { environment_id: environmentId ?? undefined, limit: 10 },
      });
      setHistory(response.data.data ?? []);
    } catch {
      setHistory([]);
    }
  }, []);

  useEffect(() => {
    void (async () => {
      setLoading(true);
      try {
        const [settingsResponse, list] = await Promise.all([
          api.get<{ data: GitHubSettings }>("/admin/deployment-github"),
          loadEnvironments(),
        ]);
        setSettings(settingsResponse.data.data);
        const first = list.find((environment) => environment.is_active)?.id ?? list[0]?.id ?? null;
        await loadHistory(first);
      } catch (err: unknown) {
        const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
        setError(message || "The GitHub connection settings could not be loaded.");
      } finally {
        setLoading(false);
      }
    })();
  }, [loadEnvironments, loadHistory]);

  useEffect(() => {
    if (selectedId === null) {
      setStatus(null);
      return;
    }
    void loadStatus(selectedId, false);
    void loadHistory(selectedId);
  }, [selectedId, loadStatus, loadHistory]);

  async function testConnection() {
    setTesting(true);
    setError("");
    setNotice("");
    setResult(null);
    try {
      const response = await api.post<{ message: string; data: Record<string, unknown> }>("/admin/deployment-github/test", {
        environment_id: selectedId ?? undefined,
      });
      setNotice(response.data.message);
      setResult({ ok: true, text: response.data.message });
      const settingsResponse = await api.get<{ data: GitHubSettings }>("/admin/deployment-github");
      setSettings(settingsResponse.data.data);
      if (selectedId !== null) await loadStatus(selectedId, true);
    } catch (err: unknown) {
      const response = (err as { response?: { data?: { message?: string } } })?.response;
      const message = response?.data?.message || "The GitHub connection could not be tested.";
      setError(message);
      setResult({ ok: false, text: message });
      const settingsResponse = await api.get<{ data: GitHubSettings }>("/admin/deployment-github").catch(() => null);
      if (settingsResponse) setSettings(settingsResponse.data.data);
    } finally {
      setTesting(false);
    }
  }

  async function run() {
    if (!pending || selectedId === null) return;

    const mode = pending.mode;
    const phrase = mode === "sync"
      ? (pending.snapshot ? "SYNCHRONISE WITH SNAPSHOT" : "SYNCHRONISE")
      : mode === "push"
        ? "COMMIT AND PUSH"
        : "BUILD APPLICATION";
    if (confirmation !== phrase) return;
    if (mode === "push" && commitMessage.trim().length < 3) return;

    setRunning(mode);
    setError("");
    setNotice("");
    setResult(null);
    setReport(null);
    setLog([
      mode === "sync"
        ? "Starting synchronisation…"
        : mode === "push"
          ? "Starting commit and push…"
          : "Starting build…",
    ]);

    try {
      const response = mode === "sync"
        ? await streamOperation<Record<string, unknown>>(
          "/admin/deployment-runs/sync/stream",
          { environment_id: selectedId, confirmation: phrase, allow_snapshot: pending.snapshot },
          (line) => setLog((current) => [...current.slice(-400), line]),
        )
        : mode === "push"
          ? await streamOperation<Record<string, unknown>>(
            "/admin/deployment-runs/push/stream",
            { environment_id: selectedId, message: commitMessage.trim(), confirmation: phrase },
            (line) => setLog((current) => [...current.slice(-400), line]),
          )
          : await streamOperation<{ report: BuildReport }>(
            "/admin/deployment-runs/build/stream",
            { environment_id: selectedId, scope: pending.scope, confirmation: phrase },
            (line) => setLog((current) => [...current.slice(-400), line]),
          );

      if (mode === "build" && response.data && "report" in response.data) {
        setReport((response.data as { report: BuildReport }).report);
      }

      setResult({ ok: response.success, text: response.message });
      if (response.success) setNotice(response.message); else setError(response.message);
      setPending(null);
      setConfirmation("");
      setCommitMessage("");

      await Promise.all([
        loadEnvironments(),
        loadStatus(selectedId, true),
        loadHistory(selectedId),
      ]);
    } catch (err: unknown) {
      const response = (err as { response?: { data?: { message?: string } } })?.response;
      const message = response?.data?.message || "The operation could not run.";
      setResult({ ok: false, text: message });
      setError(message);
      setPending(null);
      setConfirmation("");
    } finally {
      setRunning(null);
    }
  }

  const busy = running !== null;
  const dirty = status?.deployed.dirty ?? [];
  const updates = status?.updates;
  const phrase = pending
    ? (pending.mode === "sync"
      ? (pending.snapshot ? "SYNCHRONISE WITH SNAPSHOT" : "SYNCHRONISE")
      : pending.mode === "push"
        ? "COMMIT AND PUSH"
        : "BUILD APPLICATION")
    : "";

  if (loading) {
    return (
      <Panel>
        <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
          <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Loading the GitHub connection…
        </p>
      </Panel>
    );
  }

  return (
    <div className="space-y-5">
      <Panel>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
              <GitBranch size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> GitHub Sync &amp; Build Manager
            </h2>
            <p className="mt-1 max-w-2xl text-xs text-[var(--color-text-secondary)]">
              Pull the latest changes into one environment and build the application there. Every run is locked, recorded
              in the deployment history and needs a Super Administrator.
            </p>
          </div>
          <div className="flex flex-wrap gap-2">
            <button type="button" className={buttonSecondary} onClick={() => void testConnection()} disabled={busy || testing}>
              {testing ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : <Wifi size={15} aria-hidden="true" />}
              Test GitHub Connection
            </button>
            <button
              type="button"
              className={buttonSecondary}
              disabled={busy || statusLoading || selectedId === null}
              onClick={() => { if (selectedId !== null) void loadStatus(selectedId, true); }}
            >
              <RefreshCw size={15} className={statusLoading ? "animate-spin" : ""} aria-hidden="true" /> Refresh Repository Status
            </button>
          </div>
        </div>

        <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <div className="rounded-xl border border-[var(--color-border)] p-3">
            <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Repository</p>
            <p className="mt-1 truncate text-sm font-semibold text-[var(--color-text)]">
              {settings?.full_name || "Not configured"}
            </p>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              Branch {status?.repository.branch ?? settings?.branch ?? "—"}
            </p>
          </div>
          <div className="rounded-xl border border-[var(--color-border)] p-3">
            <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Connection</p>
            <p className="mt-1">
              <StatusPill
                label={settings?.last_test_ok ? "Connected" : settings?.last_test_message ? "Failed" : "Not tested"}
                tone={settings?.last_test_ok ? "success" : settings?.last_test_message ? "danger" : "neutral"}
              />
            </p>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              {settings?.credential_configured
                ? `Credential: ${settings.token_source === "environment" ? "server environment" : "saved token"}`
                : "No credential — public repository only"}
            </p>
          </div>
          <div className="rounded-xl border border-[var(--color-border)] p-3">
            <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Latest on GitHub</p>
            <p className="mt-1 font-mono text-sm font-semibold text-[var(--color-text)]">
              {short(status?.remote.commit ?? settings?.last_fetched_commit)}
            </p>
            <p className="mt-1 line-clamp-2 text-xs text-[var(--color-text-secondary)]">
              {status?.remote.message || settings?.last_fetched_commit_message || "Not read yet"}
            </p>
          </div>
          <div className="rounded-xl border border-[var(--color-border)] p-3">
            <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Environment</p>
            <p className="mt-1 truncate text-sm font-semibold text-[var(--color-text)]">{selected?.name ?? "None selected"}</p>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              Deployed {short(status?.deployed.commit ?? selected?.deployed_commit)}
              {selected?.last_build_at ? ` · built ${new Date(selected.last_build_at).toLocaleString()}` : ""}
            </p>
          </div>
        </div>

        <div className="mt-4 flex flex-wrap items-center gap-2">
          <button
            type="button"
            className={buttonPrimary}
            disabled={busy || selectedId === null}
            onClick={() => { setPending({ mode: "sync", scope: "full", snapshot: false }); setConfirmation(""); setResult(null); }}
          >
            <DownloadCloud size={15} aria-hidden="true" /> Pull Latest Changes from GitHub
          </button>
          <button
            type="button"
            className={buttonSecondary}
            disabled={busy || selectedId === null}
            onClick={() => { setPending({ mode: "push", scope: "full", snapshot: false }); setConfirmation(""); setCommitMessage(""); setResult(null); }}
          >
            <UploadCloud size={15} aria-hidden="true" /> Commit &amp; Push to GitHub
          </button>
          <button
            type="button"
            className={buttonPrimary}
            disabled={busy || selectedId === null}
            onClick={() => { setPending({ mode: "build", scope: "full", snapshot: false }); setConfirmation(""); setResult(null); }}
          >
            <Rocket size={15} aria-hidden="true" /> Build Application
          </button>
          {busy && (
            <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-[var(--color-text-secondary)]">
              <LoaderCircle size={14} className="animate-spin" aria-hidden="true" />
              {running === "sync" ? "Synchronising…" : running === "push" ? "Pushing…" : "Building…"}
            </span>
          )}
          {!busy && selectedId === null && (
            <span className="text-xs text-[var(--color-text-secondary)]">
              Register and select an environment below to pull changes and build.
            </span>
          )}
        </div>
      </Panel>

      {error && (
        <p role="alert" className="flex items-start gap-2 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">
          <AlertCircle size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> <span className="whitespace-pre-wrap">{error}</span>
        </p>
      )}
      {notice && (
        <p role="status" className="flex items-start gap-2 rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm text-emerald-700 dark:text-emerald-300">
          <CheckCircle2 size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> <span className="whitespace-pre-wrap">{notice}</span>
        </p>
      )}

      <Panel>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h3 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
              <FileDiff size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Changes waiting on GitHub
            </h3>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              The commits and files between the commit this environment runs and the branch on GitHub.
            </p>
          </div>
          {updates && (
            <StatusPill
              label={updates.available ? `${updates.ahead_by} commit(s) behind` : "Up to date"}
              tone={updates.available ? "warning" : "success"}
            />
          )}
        </div>

        {statusLoading && !status ? (
          <p className="mt-4 flex items-center gap-2 text-sm text-[var(--color-text-secondary)]">
            <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> Reading the environment…
          </p>
        ) : !status ? (
          <p className="mt-4 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-sm text-[var(--color-text-secondary)]">
            Select an environment to read its repository status.
          </p>
        ) : (
          <>
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
              <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
                <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Deployed commit</p>
                <p className="mt-1 flex items-center gap-1.5 font-mono text-sm text-[var(--color-text)]">
                  <GitCommitHorizontal size={14} aria-hidden="true" /> {short(status.deployed.commit)}
                  {status.deployed.branch ? <span className="text-xs text-[var(--color-text-secondary)]">on {status.deployed.branch}</span> : null}
                </p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Working tree: {status.deployed.working_tree}</p>
              </div>
              <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
                <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">GitHub branch</p>
                <p className="mt-1 font-mono text-sm text-[var(--color-text)]">
                  {short(status.remote.commit)} <span className="text-xs text-[var(--color-text-secondary)]">({status.repository.branch})</span>
                </p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                  {status.remote.message ?? "Not read yet"}
                  {status.remote.author ? ` — ${status.remote.author}` : ""}
                  {status.remote.date ? ` · ${new Date(status.remote.date).toLocaleString()}` : ""}
                </p>
              </div>
            </div>

            <p className="mt-3 text-xs text-[var(--color-text-secondary)]">{status.connection.message}</p>

            {dirty.length > 0 && (
              <div className="mt-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-300">
                <p className="font-semibold">This environment has uncommitted changes.</p>
                <ul className="mt-1 list-inside list-disc font-mono text-xs">
                  {dirty.slice(0, 12).map((file) => <li key={file}>{file}</li>)}
                </ul>
                <p className="mt-1 text-xs">
                  Synchronisation refuses to run until these are committed or a snapshot is approved.
                </p>
              </div>
            )}

            {updates && updates.commits.length > 0 && (
              <div className="mt-4">
                <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Commits behind</p>
                <ul className="mt-2 space-y-1.5">
                  {updates.commits.map((commit) => (
                    <li key={commit.sha} className="flex flex-wrap items-baseline gap-2 rounded-lg border border-[var(--color-border)] p-2 text-xs">
                      <span className="font-mono text-[var(--color-accent)]">{commit.short_sha ?? short(commit.sha)}</span>
                      <span className="min-w-0 flex-1 truncate text-[var(--color-text)]">{commit.message}</span>
                      <span className="text-[var(--color-text-secondary)]">{commit.author}</span>
                      {commit.date ? <span className="text-[var(--color-text-secondary)]">{new Date(commit.date).toLocaleDateString()}</span> : null}
                    </li>
                  ))}
                </ul>
              </div>
            )}

            {updates && updates.files.length > 0 && (
              <div className="mt-4">
                <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Changed files ({updates.files.length}{updates.truncated ? "+" : ""})
                </p>
                <ul className="mt-2 max-h-64 space-y-1 overflow-auto">
                  {updates.files.map((file) => (
                    <li key={file.filename} className="flex items-baseline gap-2 text-xs">
                      <span className="w-14 shrink-0 font-mono uppercase text-[var(--color-text-secondary)]">{file.status}</span>
                      <span className="min-w-0 flex-1 truncate font-mono text-[var(--color-text)]">{file.filename}</span>
                      <span className="shrink-0 text-emerald-600 dark:text-emerald-400">+{file.additions}</span>
                      <span className="shrink-0 text-rose-600 dark:text-rose-400">−{file.deletions}</span>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </>
        )}
      </Panel>

      {(log.length > 0 || report) && (
        <Panel>
          <h3 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
            <Terminal size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Execution log
          </h3>
          {report && (
            <div className="mt-3 space-y-2">
              <div className="flex flex-wrap items-center gap-2">
                <StatusPill label={report.steps.every((step) => step.ok) ? "Build passed" : "Build failed"} tone={report.steps.every((step) => step.ok) ? "success" : "danger"} />
                <span className="text-xs text-[var(--color-text-secondary)]">
                  {report.scope} · {report.commit_short ?? "unknown commit"} · {report.duration_ms} ms
                </span>
                <StatusPill
                  label={report.assets.verified ? "Assets verified" : "Assets not verified"}
                  tone={report.assets.verified ? "success" : "warning"}
                />
              </div>
              <ul className="space-y-1.5">
                {report.steps.map((step) => (
                  <li key={step.key} className="rounded-lg border border-[var(--color-border)] p-2 text-xs">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                      <span className="flex items-center gap-1.5 font-semibold text-[var(--color-text)]">
                        {step.ok
                          ? <CheckCircle2 size={13} className="text-emerald-600 dark:text-emerald-400" aria-hidden="true" />
                          : <AlertCircle size={13} className="text-rose-600 dark:text-rose-400" aria-hidden="true" />}
                        {step.label}
                      </span>
                      <span className="text-[var(--color-text-secondary)]">{step.duration_ms} ms · exit {step.exit_code}</span>
                    </div>
                    {!step.ok && step.error && <p className="mt-1 whitespace-pre-wrap text-rose-700 dark:text-rose-300">{step.error}</p>}
                  </li>
                ))}
              </ul>
              {report.warnings.length > 0 && (
                <ul className="space-y-1 text-xs text-amber-800 dark:text-amber-300">
                  {report.warnings.map((warning) => <li key={warning}>⚠ {warning}</li>)}
                </ul>
              )}
            </div>
          )}
          {log.length > 0 && (
            <pre className="mt-3 max-h-72 overflow-auto whitespace-pre-wrap rounded-xl bg-[var(--color-background)] p-3 font-mono text-xs text-[var(--color-text-secondary)]">
              {log.join("\n")}
            </pre>
          )}
        </Panel>
      )}

      {result && (
        <p
          role="status"
          className={`flex items-start gap-2 rounded-xl border p-3 text-sm ${result.ok ? "border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300" : "border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-300"}`}
        >
          {result.ok ? <CheckCircle2 size={16} className="mt-0.5 shrink-0" aria-hidden="true" /> : <AlertCircle size={16} className="mt-0.5 shrink-0" aria-hidden="true" />}
          <span className="whitespace-pre-wrap">{result.text}</span>
        </p>
      )}

      <GitHubConnectionSettings
        settings={settings ?? {
          repository_owner: "", repository_name: "", full_name: "", repository_url: "", branch: "main",
          auth_method: "token", token_configured: false, token_source: "none", credential_configured: false,
          last_tested_at: null, last_test_ok: false, last_test_message: null,
          last_fetched_commit: null, last_fetched_commit_message: null, last_fetched_at: null,
        }}
        onSaved={(saved) => { setSettings(saved); setNotice("GitHub connection settings saved."); }}
        onNotice={setNotice}
        onError={setError}
      />

      <EnvironmentManager
        environments={environments}
        selectedId={selectedId}
        onSelect={setSelectedId}
        onChanged={async () => { await loadEnvironments(); }}
        onNotice={setNotice}
        onError={setError}
      />

      <Panel>
        <h3 className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]">
          <History size={17} className="text-[var(--color-accent)]" aria-hidden="true" /> Synchronisation &amp; build history
        </h3>
        {history.length === 0 ? (
          <p className="mt-3 text-sm text-[var(--color-text-secondary)]">No synchronisation or build has run yet.</p>
        ) : (
          <div className="mt-3 overflow-x-auto">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead>
                <tr className="border-b border-[var(--color-border)] text-[11px] uppercase tracking-wider text-[var(--color-text-secondary)]">
                  <th className="py-2 pr-3">Operation</th>
                  <th className="py-2 pr-3">Result</th>
                  <th className="py-2 pr-3">Environment</th>
                  <th className="py-2 pr-3">Commit</th>
                  <th className="py-2 pr-3">Actor</th>
                  <th className="py-2">When</th>
                </tr>
              </thead>
              <tbody>
                {history.map((run) => (
                  <tr key={run.id} className="border-b border-[var(--color-border)]/60 align-top last:border-0">
                    <td className="py-2 pr-3 font-mono text-xs">{run.action}</td>
                    <td className="py-2 pr-3">
                      <StatusPill label={run.status} tone={run.status === "success" ? "success" : run.status === "failed" ? "danger" : "warning"} />
                      {run.summary && <p className="mt-1 max-w-md text-xs text-[var(--color-text-secondary)]">{run.summary}</p>}
                    </td>
                    <td className="py-2 pr-3 text-xs text-[var(--color-text-secondary)]">{run.environment ?? "—"}</td>
                    <td className="py-2 pr-3 font-mono text-xs">
                      {short(run.previous_commit)} → {short(run.new_commit)}
                    </td>
                    <td className="py-2 pr-3 text-xs text-[var(--color-text-secondary)]">{run.actor}</td>
                    <td className="py-2 text-xs text-[var(--color-text-secondary)]">
                      {run.finished_at ? new Date(run.finished_at).toLocaleString() : run.started_at ? "Running…" : "—"}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Panel>

      {pending && (
        <Modal
          title={pending.mode === "sync"
            ? "Pull the latest changes from GitHub"
            : pending.mode === "push"
              ? "Commit and push changes to GitHub"
              : "Build the application"}
          onClose={() => { if (!busy) { setPending(null); setConfirmation(""); setCommitMessage(""); } }}
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} disabled={busy} onClick={() => { setPending(null); setConfirmation(""); setCommitMessage(""); }}>Cancel</button>
              <button
                type="button"
                className={buttonPrimary}
                disabled={busy || confirmation !== phrase || (pending.mode === "push" && commitMessage.trim().length < 3)}
                onClick={() => void run()}
              >
                {busy ? <LoaderCircle size={15} className="animate-spin" aria-hidden="true" /> : null}
                {busy ? "Running…" : pending.mode === "sync" ? "Synchronise now" : pending.mode === "push" ? "Commit & push now" : "Build now"}
              </button>
            </div>
          }
        >
          <div className="space-y-3 text-sm text-[var(--color-text-secondary)]">
            <p>
              Environment <strong className="text-[var(--color-text)]">{selected?.name ?? "—"}</strong> on branch{" "}
              <strong className="text-[var(--color-text)]">{status?.repository.branch ?? selected?.branch ?? "—"}</strong>
              {pending.mode === "sync"
                ? `, currently on ${short(status?.deployed.commit ?? selected?.deployed_commit)}.`
                : `, at commit ${short(status?.deployed.commit ?? selected?.deployed_commit)}.`}
            </p>

            {pending.mode === "sync" ? (
              <>
                <p>
                  This fast-forwards the environment to the GitHub branch. Only a fast-forward is allowed: if the branch
                  has diverged, the run stops and the current release is left untouched. Tracked `.env` files are
                  preserved and nothing is reset or cleaned.
                </p>
                {updates && updates.commits.length > 0 && (
                  <p className="text-xs">
                    {updates.ahead_by} commit(s) and {updates.files.length} changed file(s) will be applied.
                  </p>
                )}
                {dirty.length > 0 && (
                  <label className="flex items-start gap-2 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-800 dark:text-amber-300">
                    <input
                      type="checkbox"
                      checked={pending.snapshot}
                      onChange={(event) => { setPending({ ...pending, snapshot: event.target.checked }); setConfirmation(""); }}
                    />
                    <span>
                      Snapshot the {dirty.length} modified file(s) first. The snapshot is stored on the environment so the
                      changes can be restored; without it the synchronisation is refused.
                    </span>
                  </label>
                )}
              </>
            ) : pending.mode === "push" ? (
              <>
                <p>
                  Stages non-sensitive changes, creates a commit on this environment, and pushes to the branch on GitHub
                  without force-pushing. Secret and local files (<span className="font-mono">.env</span>,{" "}
                  <span className="font-mono">*.env</span>, <span className="font-mono">.DS_Store</span>, private keys)
                  are automatically skipped. Pushing over HTTPS requires a fine-grained token with{" "}
                  <strong>Contents: Read and write</strong> permission.
                </p>
                {dirty.length > 0 ? (
                  <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-xs">
                    <p className="font-semibold text-[var(--color-text)]">{dirty.length} changed path(s) detected:</p>
                    <ul className="mt-1 list-inside list-disc font-mono">
                      {dirty.slice(0, 12).map((file) => <li key={file}>{file}</li>)}
                    </ul>
                  </div>
                ) : (
                  <p className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-xs">
                    Working tree is clean — any existing local commits ahead of GitHub will be pushed.
                  </p>
                )}
                <label className="block">
                  <span className="mb-1 block text-xs font-bold uppercase tracking-wider">Commit message</span>
                  <input
                    value={commitMessage}
                    onChange={(event) => setCommitMessage(event.target.value)}
                    className={inputClass}
                    placeholder="Describe the changes to commit and push"
                    maxLength={500}
                    autoComplete="off"
                  />
                </label>
              </>
            ) : (
              <>
                <div className="grid gap-2">
                  {SCOPES.map((scope) => (
                    <label key={scope.value} className={`flex items-start gap-2 rounded-xl border p-3 ${pending.scope === scope.value ? "border-[var(--color-accent)] bg-[var(--accent-bg)]/40" : "border-[var(--color-border)]"}`}>
                      <input
                        type="radio"
                        name="build-scope"
                        checked={pending.scope === scope.value}
                        onChange={() => setPending({ ...pending, scope: scope.value })}
                      />
                      <span>
                        <span className="block text-sm font-semibold text-[var(--color-text)]">{scope.label}</span>
                        <span className="block text-xs text-[var(--color-text-secondary)]">{scope.hint}</span>
                      </span>
                    </label>
                  ))}
                </div>
                <p className="text-xs">
                  Dependencies are installed from the committed lockfiles. A build never migrates, seeds or resets the
                  database.
                </p>
              </>
            )}

            {updates?.available && pending.mode === "build" && (
              <p className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-800 dark:text-amber-300">
                The environment is behind GitHub, so this builds the deployed commit. Pull the latest changes first for a
                build of the newest code.
              </p>
            )}

            <label className="block">
              <span className="mb-1 block text-xs font-bold uppercase tracking-wider">Type {phrase} to confirm</span>
              <input value={confirmation} onChange={(event) => setConfirmation(event.target.value)} className={inputClass} autoComplete="off" />
            </label>
          </div>
        </Modal>
      )}

      <p className="flex items-center gap-1.5 text-xs text-[var(--color-text-secondary)]">
        <PackageCheck size={13} aria-hidden="true" />
        Install the deployment agent on each host — see <span className="font-mono">docs/deployment/github-sync-and-build.md</span>.
      </p>
    </div>
  );
}
