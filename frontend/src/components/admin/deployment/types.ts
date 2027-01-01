/** Shared shapes for the GitHub Sync & Build Manager. */

export interface GitHubSettings {
  repository_owner: string;
  repository_name: string;
  full_name: string;
  repository_url: string;
  branch: string;
  auth_method: "token" | "none";
  token_configured: boolean;
  token_source: "panel" | "environment" | "none";
  credential_configured: boolean;
  last_tested_at: string | null;
  last_test_ok: boolean;
  last_test_message: string | null;
  last_fetched_commit: string | null;
  last_fetched_commit_message: string | null;
  last_fetched_at: string | null;
}

export type AgentMode = "local" | "ssh" | "http";

export type BuildScope = "frontend" | "backend" | "full";

export interface DeploymentEnvironmentRecord {
  id: number;
  name: string;
  type: string;
  agent_mode: AgentMode;
  endpoint: string | null;
  agent_port: number | null;
  ssh_user: string | null;
  ssh_key_configured: boolean;
  agent_token_configured: boolean;
  project_dir: string;
  frontend_dir: string | null;
  backend_dir: string | null;
  branch: string;
  repository_url: string | null;
  is_active: boolean;
  connection_status: "unknown" | "connected" | "disconnected";
  connection_detail: string | null;
  last_checked_at: string | null;
  last_sync_at: string | null;
  last_build_at: string | null;
  last_build_status: string | null;
  last_build_scope: string | null;
  deployed_commit: string | null;
  deployed_commit_at: string | null;
}

export interface CommitSummary {
  sha: string;
  short_sha?: string;
  message: string;
  author: string;
  date: string | null;
  url?: string | null;
}

export interface ChangedFile {
  filename: string;
  status: string;
  additions: number;
  deletions: number;
}

export interface RepositoryStatus {
  environment: DeploymentEnvironmentRecord;
  repository: {
    owner: string;
    name: string;
    full_name: string;
    url: string;
    branch: string;
    credential: boolean;
  };
  connection: { ok: boolean; message: string; source: string; checked_at: string };
  deployed: {
    commit: string | null;
    short: string | null;
    branch: string | null;
    dirty: string[];
    changes?: Array<{ path: string; index: string; worktree: string; kind: string }>;
    working_tree: string;
  };
  remote: {
    commit: string | null;
    short: string | null;
    message: string | null;
    author: string | null;
    date: string | null;
  };
  updates: {
    available: boolean;
    ahead_by: number;
    commits: CommitSummary[];
    files: ChangedFile[];
    source: string;
    truncated: boolean;
  };
  synchronised: boolean | null;
}

export interface RunRecord {
  id: number;
  action: string;
  status: string;
  actor: string;
  environment: string | null;
  reference?: string | null;
  previous_commit?: string | null;
  new_commit?: string | null;
  summary: string | null;
  error?: string | null;
  output?: string | null;
  duration_ms: number | null;
  started_at: string | null;
  finished_at: string | null;
}

export interface BuildReportStep {
  key: string;
  label: string;
  ok: boolean;
  duration_ms: number;
  exit_code: number;
  output: string;
  error: string | null;
}

export interface BuildReport {
  scope: string;
  environment: string;
  branch: string | null;
  commit: string | null;
  commit_short: string | null;
  remote_commit: string | null;
  synchronisation_required: boolean;
  package_manager?: string;
  steps: BuildReportStep[];
  warnings: string[];
  assets: { verified: boolean; path: string };
  started_at: string;
  finished_at: string | null;
  duration_ms: number;
}

export const ENVIRONMENT_TYPES: Array<{ value: string; label: string }> = [
  { value: "local_servbay", label: "Local development — ServBay (Windows)" },
  { value: "local_other", label: "Local development — other" },
  { value: "shared_hosting", label: "Shared hosting" },
  { value: "vps", label: "VPS" },
  { value: "staging", label: "Staging server" },
  { value: "production", label: "Production hosting" },
];

export const AGENT_MODES: Array<{ value: AgentMode; label: string }> = [
  { value: "local", label: "Local agent (this server)" },
  { value: "ssh", label: "SSH (restricted commands)" },
  { value: "http", label: "Signed HTTPS agent" },
];
