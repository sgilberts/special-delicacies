import { useEffect, useMemo, useState } from "react";
import {
  FileCode,
  Search,
  Calendar,
  Eye,
  RefreshCw,
  AlertCircle,
  X,
} from "lucide-react";
import type { AdminAuditLogItem } from "@/types/api";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { useCollection } from "@/hooks/useCollection";

/** Midnight (local) of a `Y-m-d` value, or null when the field is empty. */
function dayStart(value: string): number | null {
  return value ? new Date(`${value}T00:00:00`).getTime() : null;
}

/** The last millisecond (local) of a `Y-m-d` value, or null when empty. */
function dayEnd(value: string): number | null {
  return value ? new Date(`${value}T23:59:59.999`).getTime() : null;
}

export default function AdminAuditLogsPage() {
  const restaurantName = useRestaurantName();
  // The whole audit trail is read once into the browser cache; paging, sorting,
  // searching and the action/date filters then run in the browser, so the table
  // never re-reads the list.
  const { rows: logs, loading, error: collectionError, refresh } = useCollection<AdminAuditLogItem>("/admin/audit-logs");
  // Dismissing hides this message only; a later failure reads differently and
  // shows again.
  const [dismissedError, setDismissedError] = useState("");
  const error = collectionError && collectionError !== dismissedError ? collectionError : "";

  // Filters
  const [search, setSearch] = useState("");
  const [actionFilter, setActionFilter] = useState("");
  const [fromDate, setFromDate] = useState("");
  const [toDate, setToDate] = useState("");

  // Inspector modal
  const [inspectLog, setInspectLog] = useState<AdminAuditLogItem | null>(null);

  useEffect(() => {
    document.title = `Audit Trail | ${restaurantName} Admin`;
  }, [restaurantName]);

  const visibleLogs = useMemo(() => {
    const term = search.trim().toLowerCase();
    const from = dayStart(fromDate);
    const to = dayEnd(toDate);
    return logs.filter((log) => {
      if (actionFilter && log.action !== actionFilter) return false;
      const created = new Date(log.created_at).getTime();
      if (from !== null && !(created >= from)) return false;
      if (to !== null && !(created <= to)) return false;
      if (!term) return true;
      return [log.description, log.action, log.entity_id, log.user?.name, log.user?.email]
        .some((value) => (value ?? "").toLowerCase().includes(term));
    });
  }, [logs, search, actionFilter, fromDate, toDate]);

  const getActionBadge = (action: string) => {
    if (action.includes("create")) {
      return "bg-emerald-100 text-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300";
    }
    if (action.includes("update") || action.includes("transition")) {
      return "bg-blue-100 text-blue-800 dark:bg-blue-950/60 dark:text-blue-300";
    }
    if (action.includes("deactivate") || action.includes("delete") || action.includes("revoke")) {
      return "bg-rose-100 text-rose-800 dark:bg-rose-950/60 dark:text-rose-300";
    }
    if (action.includes("activate") || action.includes("confirm")) {
      return "bg-teal-100 text-teal-800 dark:bg-teal-950/60 dark:text-teal-300";
    }
    if (action.includes("password")) {
      return "bg-purple-100 text-purple-800 dark:bg-purple-950/60 dark:text-purple-300";
    }
    return "bg-zinc-100 text-zinc-800 dark:bg-zinc-800 dark:text-zinc-300";
  };

  // The timestamp and the action stay sortable; the cached set is sorted in the
  // browser and arrives newest first from the API.
  const columns: DataTableColumn<AdminAuditLogItem>[] = [
    {
      key: "created_at",
      label: "Timestamp",
      sortValue: (log) => log.created_at,
      sortType: "date",
      render: (log) => (
        <span className="whitespace-nowrap text-xs text-[var(--color-text-secondary)]">
          {new Date(log.created_at).toLocaleString()}
        </span>
      ),
    },
    {
      key: "actor",
      label: "Actor",
      render: (log) => (
        <div className="flex items-center gap-2">
          <div className="flex h-7 w-7 items-center justify-center rounded-full bg-[var(--brand-copper)]/10 text-xs font-bold text-[var(--brand-copper)]">
            {log.user?.name ? log.user.name.charAt(0).toUpperCase() : "S"}
          </div>
          <div>
            <p className="text-xs font-semibold text-[var(--color-text)]">{log.user?.name ?? "System / CLI"}</p>
            {log.user?.email && (
              <p className="font-mono text-[10px] text-[var(--color-text-secondary)]">{log.user.email}</p>
            )}
          </div>
        </div>
      ),
    },
    {
      key: "action",
      label: "Action",
      sortValue: (log) => log.action,
      sortType: "status",
      cardTitle: true,
      render: (log) => (
        <span
          className={`inline-flex rounded-full px-2 py-0.5 font-mono text-[11px] font-semibold ${getActionBadge(log.action)}`}
        >
          {log.action}
        </span>
      ),
    },
    {
      key: "description",
      label: "Description",
      render: (log) => <span className="text-xs text-[var(--color-text)]">{log.description}</span>,
    },
    {
      key: "ip_address",
      label: "Origin IP",
      hideBelow: "lg",
      render: (log) => (
        <span className="font-mono text-xs text-[var(--color-text-secondary)]">{log.ip_address || "127.0.0.1"}</span>
      ),
    },
    {
      key: "details",
      label: "Details",
      align: "right",
      cardActions: true,
      render: (log) =>
        log.old_values || log.new_values ? (
          <Tooltip label="Inspect the before and after values of this audit record">
            <button
              type="button"
              onClick={() => setInspectLog(log)}
              className="inline-flex items-center gap-1 rounded-lg border border-[var(--color-border)] px-2.5 py-1 text-xs font-semibold text-[var(--color-text)] transition-colors hover:bg-[var(--color-surface-secondary)]"
            >
              <Eye size={12} /> Inspect
            </button>
          </Tooltip>
        ) : null,
    },
  ];

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-2 border-b border-[var(--color-border)]">
        <div>
          <h1 className="text-2xl sm:text-3xl font-extrabold tracking-tight text-[var(--color-text)]">
            Administrative Audit Trail
          </h1>
          <p className="text-sm text-[var(--color-text-secondary)] mt-1">
            Immutable traceability records for {restaurantName} staff, roles, settings, content, and orders
          </p>
        </div>

        <div className="flex items-center gap-2 self-start sm:self-auto">
          <span className="text-xs font-semibold px-3 py-1.5 rounded-lg bg-[var(--color-surface)] border border-[var(--color-border)] text-[var(--color-text)]">
            {logs.length} total audit records
          </span>
          <Tooltip label="Refresh the audit logs">
            <button
              type="button"
              onClick={() => void refresh()}
              className="p-2 border border-[var(--color-border)] bg-[var(--color-surface)] hover:bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)] rounded-xl transition-colors"
              aria-label="Refresh the audit logs"
            >
              <RefreshCw size={16} />
            </button>
          </Tooltip>
        </div>
      </div>

      {/* Notifications */}
      {error && (
        <div className="p-4 rounded-xl bg-rose-50 dark:bg-rose-950/30 border border-rose-200 dark:border-rose-900/50 flex items-center justify-between gap-4">
          <div className="flex items-center gap-3">
            <AlertCircle className="text-rose-600 dark:text-rose-400 shrink-0" size={20} />
            <p className="text-sm text-rose-700 dark:text-rose-300">{error}</p>
          </div>
          <Tooltip label="Dismiss this error message">
            <button
              type="button"
              onClick={() => setDismissedError(collectionError)}
              className="text-rose-600 hover:text-rose-800"
              aria-label="Dismiss this error message"
            >
              <X size={18} />
            </button>
          </Tooltip>
        </div>
      )}

      {/* Filter and Search Bar */}
      <div className="p-4 rounded-2xl bg-[var(--color-surface)] border border-[var(--color-border)] shadow-xs space-y-3">
        <div className="flex flex-col md:flex-row gap-3">
          <div className="relative flex-1">
            <Search
              size={18}
              className="absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]"
            />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search by description, actor name, action..."
              className="w-full pl-10 pr-4 py-2 bg-[var(--color-background)] border border-[var(--color-border)] rounded-xl text-sm text-[var(--color-text)] placeholder-[var(--color-text-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
            />
          </div>

          <div className="flex flex-wrap items-center gap-2">
            <select
              value={actionFilter}
              onChange={(e) => setActionFilter(e.target.value)}
              className="px-3 py-2 bg-[var(--color-background)] border border-[var(--color-border)] rounded-xl text-xs font-semibold text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
            >
              <option value="">All Actions</option>
              <option value="staff.create">Staff Created</option>
              <option value="staff.update">Staff Updated</option>
              <option value="staff.activate">Staff Activated</option>
              <option value="staff.deactivate">Staff Deactivated</option>
              <option value="staff.password_reset">Password Reset</option>
              <option value="role.permissions_update">Role Permissions</option>
              <option value="order.confirm_payment">Payment Confirmed</option>
              <option value="order.status_transition">Order Transition</option>
              <option value="settings.update">Settings Updated</option>
              <option value="website_content.update">Website Content</option>
            </select>
          </div>
        </div>

        {/* Date Filter Row */}
        <div className="flex flex-wrap items-center gap-2 pt-2 border-t border-[var(--color-border)]/60 text-xs">
          <span className="text-[var(--color-text-secondary)] font-semibold flex items-center gap-1">
            <Calendar size={14} /> Filter Dates:
          </span>
          <input
            type="date"
            value={fromDate}
            onChange={(e) => setFromDate(e.target.value)}
            className="px-2.5 py-1.5 bg-[var(--color-background)] border border-[var(--color-border)] rounded-lg text-xs text-[var(--color-text)]"
          />
          <span className="text-[var(--color-text-secondary)]">to</span>
          <input
            type="date"
            value={toDate}
            onChange={(e) => setToDate(e.target.value)}
            className="px-2.5 py-1.5 bg-[var(--color-background)] border border-[var(--color-border)] rounded-lg text-xs text-[var(--color-text)]"
          />
          {(fromDate || toDate) && (
            <button
              type="button"
              onClick={() => {
                setFromDate("");
                setToDate("");
              }}
              className="text-xs text-[var(--brand-copper)] hover:underline ml-1"
            >
              Clear
            </button>
          )}
        </div>
      </div>

      {/* Logs table — the cached set is paged, sorted and filtered in the browser */}
      <DataTable
        columns={columns}
        rows={visibleLogs}
        rowKey={(log) => log.id}
        caption={`${restaurantName} administrative audit trail`}
        loading={loading}
        emptyLabel={`No ${restaurantName} audit records match these filters. Administrative actions will appear here automatically.`}
      />

      {/* INSPECT CHANGES MODAL */}
      {inspectLog && (
        <div className="fixed inset-0 z-50 bg-black/60 backdrop-blur-xs flex items-center justify-center p-4">
          <div className="w-full max-w-xl rounded-2xl bg-[var(--color-surface)] border border-[var(--color-border)] shadow-xl overflow-hidden max-h-[85vh] flex flex-col">
            <div className="p-5 border-b border-[var(--color-border)] flex items-center justify-between">
              <div>
                <h2 className="text-base font-bold text-[var(--color-text)] flex items-center gap-2">
                  <FileCode size={18} className="text-[var(--brand-copper)]" />
                  Audit Record Change Inspector
                </h2>
                <p className="text-xs text-[var(--color-text-secondary)] mt-0.5">
                  Action: {inspectLog.action} on {new Date(inspectLog.created_at).toLocaleString()}
                </p>
              </div>
              <Tooltip label="Close the change inspector">
                <button
                  type="button"
                  onClick={() => setInspectLog(null)}
                  className="text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                  aria-label="Close the change inspector"
                >
                  <X size={20} />
                </button>
              </Tooltip>
            </div>

            <div className="p-5 overflow-y-auto space-y-4 text-xs font-mono">
              <div className="p-3 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)]">
                <span className="text-[10px] uppercase font-bold text-[var(--color-text-secondary)] block font-sans mb-1">
                  Description
                </span>
                <p className="font-sans text-xs text-[var(--color-text)] font-medium">
                  {inspectLog.description}
                </p>
              </div>

              {inspectLog.old_values && (
                <div>
                  <span className="text-[10px] uppercase font-bold text-[var(--color-text-secondary)] block font-sans mb-1">
                    Previous State (Before)
                  </span>
                  <pre className="p-3 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] overflow-x-auto text-[11px] text-rose-700 dark:text-rose-400">
                    {JSON.stringify(inspectLog.old_values, null, 2)}
                  </pre>
                </div>
              )}

              {inspectLog.new_values && (
                <div>
                  <span className="text-[10px] uppercase font-bold text-[var(--color-text-secondary)] block font-sans mb-1">
                    Updated State (After)
                  </span>
                  <pre className="p-3 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] overflow-x-auto text-[11px] text-emerald-700 dark:text-emerald-400">
                    {JSON.stringify(inspectLog.new_values, null, 2)}
                  </pre>
                </div>
              )}
            </div>

            <div className="p-4 border-t border-[var(--color-border)] text-right bg-[var(--color-surface)]">
              <button
                type="button"
                onClick={() => setInspectLog(null)}
                className="px-4 py-2 rounded-xl bg-[var(--color-surface-secondary)] hover:bg-[var(--color-border)] text-xs font-semibold text-[var(--color-text)] transition-colors"
              >
                Close Inspector
              </button>
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
