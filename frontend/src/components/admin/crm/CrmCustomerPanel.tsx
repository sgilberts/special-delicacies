import { useCallback, useEffect, useState } from "react";
import { AlertCircle, History, Loader2, Plus, RefreshCw, StickyNote, Tag, X } from "lucide-react";
import api from "@/lib/api";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import type { CrmCategory, CrmHistoryMeta, CrmHistoryRow, CrmNote, CrmProfile } from "@/types/crm";
import { categoryTone, formatCrmDate, formatCrmDateTime, formatMoney, formatPoints } from "@/lib/crm";

interface CrmCustomerPanelProps {
  customerId: number;
  categories: CrmCategory[];
  canManageCategories: boolean;
  canManageNotes: boolean;
  canViewHistory: boolean;
  onClose: () => void;
  onChanged: () => void;
}

type ProfilePayload = {
  customer: CrmProfile;
  notes: CrmNote[];
  customer_value: { available: boolean; reason: string };
};

/**
 * Phase 20 — the CRM panel for one customer.
 *
 * Everything shown is an existing record read through the CRM endpoints. The
 * panel never calculates a financial figure and never shows lifetime value while
 * the metric basis is unapproved.
 */
export default function CrmCustomerPanel({
  customerId,
  categories,
  canManageCategories,
  canManageNotes,
  canViewHistory,
  onClose,
  onChanged,
}: CrmCustomerPanelProps) {
  const confirm = useConfirm();
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [payload, setPayload] = useState<ProfilePayload | null>(null);
  const [history, setHistory] = useState<CrmHistoryRow[]>([]);
  const [historyMeta, setHistoryMeta] = useState<CrmHistoryMeta | null>(null);
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [note, setNote] = useState("");
  const [busy, setBusy] = useState(false);
  const [selectedCategory, setSelectedCategory] = useState("");

  const load = useCallback(async () => {
    setState("loading");
    setError("");
    try {
      const response = await api.get<{ data: ProfilePayload }>(`/admin/crm/customers/${customerId}`);
      setPayload(response.data.data);
      setState("ready");
    } catch {
      setState("error");
    }
  }, [customerId]);

  const loadHistory = useCallback(async () => {
    if (!canViewHistory) return;
    try {
      const response = await api.get<{ data: { data: CrmHistoryRow[]; meta: CrmHistoryMeta } }>(
        `/admin/crm/customers/${customerId}/history?per_page=25`,
      );
      setHistory(response.data.data.data);
      setHistoryMeta(response.data.data.meta);
    } catch {
      setHistory([]);
    }
  }, [canViewHistory, customerId]);

  useEffect(() => {
    void load();
    void loadHistory();
  }, [load, loadHistory]);

  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") onClose();
    };
    document.addEventListener("keydown", onKeyDown);
    return () => document.removeEventListener("keydown", onKeyDown);
  }, [onClose]);

  const assign = async (slug: string) => {
    if (!slug) return;
    setBusy(true);
    setError("");
    try {
      await api.post(`/admin/crm/customers/${customerId}/categories`, { category: slug });
      setSelectedCategory("");
      setMessage("Category assigned.");
      await load();
      onChanged();
    } catch (cause) {
      const failure = cause as { response?: { data?: { message?: string } } };
      setError(failure.response?.data?.message ?? "The category could not be assigned.");
    } finally {
      setBusy(false);
    }
  };

  const remove = async (slug: string) => {
    if (!await confirm({
      title: "Remove category?",
      message: "This customer will no longer hold this category. At least one category must remain.",
      confirmLabel: "Remove category",
      tone: "danger",
    })) return;
    setBusy(true);
    setError("");
    try {
      await api.delete(`/admin/crm/customers/${customerId}/categories/${slug}`);
      setMessage("Category removed.");
      await load();
      onChanged();
    } catch (cause) {
      const failure = cause as { response?: { data?: { message?: string } } };
      setError(failure.response?.data?.message ?? "The category could not be removed.");
    } finally {
      setBusy(false);
    }
  };

  const saveNote = async () => {
    if (note.trim() === "") return;
    setBusy(true);
    setError("");
    try {
      await api.post(`/admin/crm/customers/${customerId}/notes`, { body: note.trim() });
      setNote("");
      setMessage("Internal note recorded.");
      await load();
    } catch {
      setError("The note could not be saved.");
    } finally {
      setBusy(false);
    }
  };

  const assigned = new Set((payload?.customer.categories ?? []).map((category) => category.slug));
  const available = categories.filter((category) => !assigned.has(category.slug));

  return (
    <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/60 p-4 backdrop-blur-xs">
      <div
        role="dialog"
        aria-modal="true"
        aria-labelledby="crm-panel-title"
        className="my-8 w-full max-w-4xl overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-xl"
      >
        <div className="flex items-start justify-between gap-3 border-b border-[var(--color-border)] p-5">
          <div className="min-w-0">
            <h2 id="crm-panel-title" className="truncate text-lg font-bold text-[var(--color-text)]">
              {payload?.customer.name ?? "Customer"}
            </h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
              {payload ? `${payload.customer.reference} · Joined ${formatCrmDate(payload.customer.joined_at)}` : "Loading customer…"}
            </p>
          </div>
          <button type="button" onClick={onClose} aria-label="Close CRM panel" className="text-[var(--color-text-secondary)] hover:text-[var(--color-text)]">
            <X size={20} />
          </button>
        </div>

        <div className="max-h-[72vh] space-y-6 overflow-y-auto p-5">
          {state === "loading" && (
            <p role="status" className="flex items-center gap-2 py-8 text-sm text-[var(--color-text-secondary)]">
              <Loader2 size={18} className="animate-spin" /> Loading the CRM profile…
            </p>
          )}

          {state === "error" && (
            <div role="alert" className="rounded-xl border border-rose-200 bg-rose-50 p-4 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
              This customer could not be loaded.
              <button type="button" onClick={() => void load()} className="ml-2 font-semibold underline">Retry</button>
            </div>
          )}

          {state === "ready" && payload && (
            <>
              {message && (
                <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">
                  {message}
                </p>
              )}
              {error && (
                <p role="alert" className="flex items-start gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
                  <AlertCircle size={16} className="mt-0.5" /> {error}
                </p>
              )}

              {/* Categories (C1) */}
              <section aria-labelledby="crm-categories-heading">
                <h3 id="crm-categories-heading" className="mb-2 flex items-center gap-2 text-sm font-bold text-[var(--color-text)]">
                  <Tag size={15} className="text-[var(--brand-copper)]" /> Customer categories
                </h3>
                <p className="mb-2 text-xs text-[var(--color-text-secondary)]">
                  A customer may hold several categories. <strong>Individual</strong> is a stored category, not an implied default, and at least one must remain.
                </p>
                <ul className="flex flex-wrap gap-2">
                  {payload.customer.categories.map((category) => (
                    <li key={`${category.slug}-${category.assigned_at}`} className="inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-semibold">
                      <span className={categoryTone(category.slug ?? "")}>{category.name}</span>
                      {canManageCategories && (
                        <button
                          type="button"
                          disabled={busy}
                          onClick={() => category.slug && void remove(category.slug)}
                          aria-label={`Remove ${category.name} category`}
                          className="text-[var(--color-text-secondary)] hover:text-[var(--color-danger)] disabled:opacity-40"
                        >
                          <X size={12} />
                        </button>
                      )}
                    </li>
                  ))}
                </ul>
                {canManageCategories && available.length > 0 && (
                  <div className="mt-3 flex flex-wrap items-center gap-2">
                    <label htmlFor="crm-category-select" className="text-xs font-semibold text-[var(--color-text-secondary)]">Add a category</label>
                    <select
                      id="crm-category-select"
                      value={selectedCategory}
                      onChange={(event) => setSelectedCategory(event.target.value)}
                      className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-xs font-semibold text-[var(--color-text)]"
                    >
                      <option value="">Choose…</option>
                      {available.map((category) => (
                        <option key={category.slug} value={category.slug}>{category.name}</option>
                      ))}
                    </select>
                    <button
                      type="button"
                      disabled={busy || selectedCategory === ""}
                      onClick={() => void assign(selectedCategory)}
                      className="btn-accent inline-flex items-center gap-1 px-3 py-2 text-xs font-semibold disabled:opacity-40"
                    >
                      <Plus size={13} /> Assign
                    </button>
                  </div>
                )}
              </section>

              {/* Activity and loyalty */}
              <section aria-labelledby="crm-activity-heading" className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                  <h3 id="crm-activity-heading" className="mb-2 text-sm font-bold text-[var(--color-text)]">Recorded activity</h3>
                  <dl className="space-y-1 text-sm">
                    <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Restaurant orders</dt><dd className="font-semibold text-[var(--color-text)]">{payload.customer.activity_counts.orders}</dd></div>
                    <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Catering requests</dt><dd className="font-semibold text-[var(--color-text)]">{payload.customer.activity_counts.catering_requests}</dd></div>
                    <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Reservations</dt><dd className="font-semibold text-[var(--color-text)]">{payload.customer.activity_counts.reservations}</dd></div>
                    <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Feedback on file</dt><dd className="font-semibold text-[var(--color-text)]">{payload.customer.activity_counts.feedback}</dd></div>
                  </dl>
                </div>
                <div>
                  <h3 className="mb-2 text-sm font-bold text-[var(--color-text)]">Loyalty</h3>
                  {payload.customer.loyalty ? (
                    <dl className="space-y-1 text-sm">
                      <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Points balance</dt><dd className="font-semibold text-[var(--color-text)]">{formatPoints(payload.customer.loyalty.points_balance)}</dd></div>
                      <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Lifetime earned</dt><dd className="text-[var(--color-text)]">{formatPoints(payload.customer.loyalty.lifetime_earned)}</dd></div>
                      <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Lifetime reversed</dt><dd className="text-[var(--color-text)]">{formatPoints(payload.customer.loyalty.lifetime_reversed)}</dd></div>
                    </dl>
                  ) : (
                    <p className="text-xs text-[var(--color-text-secondary)]">Your role does not include loyalty viewing.</p>
                  )}
                  <p className="mt-2 text-[11px] text-[var(--color-text-secondary)]">{payload.customer_value.reason}</p>
                </div>
              </section>

              {/* Internal notes */}
              <section aria-labelledby="crm-notes-heading">
                <h3 id="crm-notes-heading" className="mb-2 flex items-center gap-2 text-sm font-bold text-[var(--color-text)]">
                  <StickyNote size={15} className="text-[var(--brand-copper)]" /> Internal notes
                </h3>
                {payload.notes.length === 0 ? (
                  <p className="text-xs text-[var(--color-text-secondary)]">No internal notes recorded.</p>
                ) : (
                  <ul className="space-y-2">
                    {payload.notes.map((entry) => (
                      <li key={entry.id} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3 text-sm">
                        <p className="text-[var(--color-text)]">{entry.body}</p>
                        <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">
                          {entry.author ?? "Staff"} · {formatCrmDateTime(entry.created_at)}
                        </p>
                      </li>
                    ))}
                  </ul>
                )}
                {canManageNotes && (
                  <div className="mt-3 space-y-2">
                    <label htmlFor="crm-note-body" className="text-xs font-semibold text-[var(--color-text-secondary)]">Add an internal note</label>
                    <textarea
                      id="crm-note-body"
                      value={note}
                      onChange={(event) => setNote(event.target.value)}
                      rows={2}
                      maxLength={2000}
                      className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]"
                    />
                    <button
                      type="button"
                      disabled={busy || note.trim() === ""}
                      onClick={() => void saveNote()}
                      className="btn-accent px-3 py-2 text-xs font-semibold disabled:opacity-40"
                    >
                      Save note
                    </button>
                  </div>
                )}
              </section>

              {/* Consolidated history */}
              <section aria-labelledby="crm-history-heading">
                <h3 id="crm-history-heading" className="mb-2 flex items-center gap-2 text-sm font-bold text-[var(--color-text)]">
                  <History size={15} className="text-[var(--brand-copper)]" /> Service history
                </h3>
                {!canViewHistory ? (
                  <p className="text-xs text-[var(--color-text-secondary)]">Reading the consolidated history requires its own permission.</p>
                ) : history.length === 0 ? (
                  <p className="text-xs text-[var(--color-text-secondary)]">No recorded service history for this customer.</p>
                ) : (
                  <>
                    <ul className="divide-y divide-[var(--color-border)] rounded-xl border border-[var(--color-border)]">
                      {history.map((row, index) => (
                        <li key={`${row.source}-${row.reference}-${index}`} className="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                          <span className="min-w-0">
                            <span className="font-semibold text-[var(--color-text)]">{row.label}</span>
                            <span className="ml-2 font-mono text-[11px] text-[var(--color-text-secondary)]">{row.reference}</span>
                          </span>
                          <span className="flex items-center gap-3 text-xs text-[var(--color-text-secondary)]">
                            {row.financial && <span className="font-semibold text-[var(--color-text)]">{formatMoney(row.currency, row.amount)}</span>}
                            <span className="capitalize">{row.status ?? "—"}</span>
                            <span>{formatCrmDateTime(row.occurred_at)}</span>
                          </span>
                        </li>
                      ))}
                    </ul>
                    {historyMeta && (
                      <p className="mt-2 text-[11px] text-[var(--color-text-secondary)]">
                        Showing {history.length} of {historyMeta.total} records.
                        {historyMeta.financial_rows_included
                          ? " Financial rows are included because your role holds a financial grant."
                          : " Financial rows are hidden because your role has no financial grant."}
                      </p>
                    )}
                  </>
                )}
              </section>
            </>
          )}
        </div>

        <div className="flex items-center justify-between gap-2 border-t border-[var(--color-border)] p-4">
          <button type="button" onClick={() => { void load(); void loadHistory(); }} className="btn-ghost inline-flex items-center gap-1.5 px-3 py-2 text-sm font-semibold">
            <RefreshCw size={14} /> Refresh
          </button>
          <button type="button" onClick={onClose} className="btn-ghost px-4 py-2 text-sm font-semibold">Close</button>
        </div>
      </div>
    </div>
  );
}
