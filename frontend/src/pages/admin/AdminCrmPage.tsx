import { useCallback, useEffect, useState } from "react";
import { AlertCircle, Loader2, RefreshCw, Search, UsersRound } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { can, CRM_PERMISSIONS, categoryTone, formatCrmDate, formatPoints } from "@/lib/crm";
import type { CrmCategory, CrmCustomerRow, CrmSegment } from "@/types/crm";
import SegmentStrip from "@/components/admin/crm/SegmentStrip";
import CrmCustomerPanel from "@/components/admin/crm/CrmCustomerPanel";

interface ListResponse {
  data: CrmCustomerRow[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
}

/**
 * Phase 20 — the customer CRM workspace.
 *
 * One page over the existing customer records: computed segments, the explicit
 * category of each account, and a panel that aggregates the customer's existing
 * service history. Nothing here duplicates a customer record or computes money.
 */
export default function AdminCrmPage() {
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const roles = user?.roles ?? [];

  const canView = can(permissions, roles, CRM_PERMISSIONS.view);
  const canSeeSegments = can(permissions, roles, CRM_PERMISSIONS.segments);
  const canManageCategories = can(permissions, roles, CRM_PERMISSIONS.categories);
  const canManageNotes = can(permissions, roles, CRM_PERMISSIONS.notes);
  const canViewHistory = can(permissions, roles, CRM_PERMISSIONS.history);
  const canSeeLoyalty = can(permissions, roles, CRM_PERMISSIONS.loyaltyView);

  const [rows, setRows] = useState<CrmCustomerRow[]>([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: 20, total: 0 });
  const [categories, setCategories] = useState<CrmCategory[]>([]);
  const [segments, setSegments] = useState<CrmSegment[]>([]);
  const [search, setSearch] = useState("");
  const [categoryFilter, setCategoryFilter] = useState("");
  const [page, setPage] = useState(1);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState("");
  const [selected, setSelected] = useState<number | null>(null);

  useEffect(() => {
    document.title = "Customer CRM | Special Delicacies Admin";
  }, []);

  const load = useCallback(async () => {
    if (!canView) return;
    setState("loading");
    setError("");
    try {
      const response = await api.get<ListResponse>("/admin/crm/customers", {
        params: { page, per_page: 20, ...(search.trim() !== "" ? { search: search.trim() } : {}), ...(categoryFilter !== "" ? { category: categoryFilter } : {}) },
      });
      setRows(response.data.data);
      setMeta(response.data.meta);
      setState("ready");
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string } } };
      setState("error");
      setError(failure.response?.status === 403 ? "You do not have permission to open the CRM." : failure.response?.data?.message ?? "The CRM could not be loaded.");
    }
  }, [canView, categoryFilter, page, search]);

  useEffect(() => {
    void load();
  }, [load]);

  useEffect(() => {
    if (!canView) return;
    api.get<{ data: CrmCategory[] }>("/admin/crm/categories").then((response) => setCategories(response.data.data)).catch(() => setCategories([]));
  }, [canView]);

  useEffect(() => {
    if (!canSeeSegments) return;
    api.get<{ data: { segments: CrmSegment[] } }>("/admin/crm/segments").then((response) => setSegments(response.data.data.segments)).catch(() => setSegments([]));
  }, [canSeeSegments]);

  if (!canView) {
    return (
      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-6">
        <h1 className="text-lg font-black text-[var(--color-text)]">Customer CRM</h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
          Your role does not include the CRM permission. Ask an administrator to grant the CRM area you need in Roles &amp; Permissions.
        </p>
      </section>
    );
  }

  return (
    <div className="space-y-4">
      <header>
        <h1 className="flex items-center gap-2 text-xl font-black tracking-tight text-[var(--color-text)]">
          <UsersRound size={20} className="text-[var(--brand-copper)]" /> Customer CRM
        </h1>
        <p className="mt-1 max-w-3xl text-sm text-[var(--color-text-secondary)]">
          Customer relationships built from the existing customer, order and service records. Categories are a classification of a customer
          account and are never derived from an organisation type. Guest orders are never matched to an account by phone or email.
        </p>
      </header>

      {canSeeSegments && <SegmentStrip segments={segments} />}

      <div className="flex flex-col gap-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 lg:flex-row lg:items-center">
        <div className="relative min-w-0 flex-1">
          <Search size={18} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
          <input
            type="search"
            value={search}
            onChange={(event) => { setSearch(event.target.value); setPage(1); }}
            placeholder="Search by name, email or phone…"
            aria-label="Search customers in the CRM"
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] py-2 pl-10 pr-4 text-sm text-[var(--color-text)] placeholder-[var(--color-text-secondary)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          />
        </div>
        <select
          value={categoryFilter}
          onChange={(event) => { setCategoryFilter(event.target.value); setPage(1); }}
          aria-label="Filter by customer category"
          className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-xs font-semibold text-[var(--color-text)]"
        >
          <option value="">All categories</option>
          {categories.map((category) => (
            <option key={category.slug} value={category.slug}>{category.name}</option>
          ))}
        </select>
        <button
          type="button"
          onClick={() => void load()}
          aria-label="Refresh CRM list"
          className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-2 text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
        >
          <RefreshCw size={16} />
        </button>
      </div>

      {error && (
        <p role="alert" className="flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
          <AlertCircle size={16} /> {error}
        </p>
      )}

      <div className="overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)]">
        {state === "loading" ? (
          <p role="status" className="flex items-center justify-center gap-2 p-12 text-sm text-[var(--color-text-secondary)]">
            <Loader2 size={20} className="animate-spin" /> Loading customers…
          </p>
        ) : rows.length === 0 ? (
          <div className="space-y-1 p-12 text-center">
            <UsersRound size={28} className="mx-auto text-[var(--color-text-secondary)] opacity-50" />
            <p className="font-semibold text-[var(--color-text)]">No customers to show</p>
            <p className="text-xs text-[var(--color-text-secondary)]">Adjust the search or category filter, or add a customer from the Customers screen.</p>
          </div>
        ) : (
          <>
            <div className="hidden overflow-x-auto md:block">
              <table className="w-full text-left text-sm">
                <thead>
                  <tr className="border-b border-[var(--color-border)] bg-[var(--color-background)]/50 text-xs font-semibold uppercase tracking-wider text-[var(--color-text-secondary)]">
                    <th scope="col" className="px-5 py-3">Customer</th>
                    <th scope="col" className="px-5 py-3">Categories</th>
                    <th scope="col" className="px-5 py-3">Contact</th>
                    {canSeeLoyalty && <th scope="col" className="px-5 py-3">Points</th>}
                    <th scope="col" className="px-5 py-3">Last activity</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {rows.map((row) => (
                    <tr key={row.id} className="transition-colors hover:bg-[var(--color-surface-secondary)]/40">
                      <td className="px-5 py-3">
                        <button type="button" onClick={() => setSelected(row.id)} className="text-left font-semibold text-[var(--color-text)] hover:text-[var(--brand-copper)]">
                          {row.name}
                        </button>
                        <p className="font-mono text-[11px] text-[var(--color-text-secondary)]">{row.reference}</p>
                      </td>
                      <td className="px-5 py-3">
                        <span className="flex flex-wrap gap-1">
                          {row.categories.map((slug) => (
                            <span key={slug} className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold capitalize ${categoryTone(slug)}`}>{slug}</span>
                          ))}
                        </span>
                      </td>
                      <td className="px-5 py-3 text-xs">
                        <p className="break-all text-[var(--color-text)]">{row.email ?? "No email recorded"}</p>
                        <p className="text-[var(--color-text-secondary)]">{row.phone}</p>
                      </td>
                      {canSeeLoyalty && <td className="px-5 py-3 text-xs font-semibold text-[var(--color-text)]">{formatPoints(row.points_balance)}</td>}
                      <td className="px-5 py-3 text-xs text-[var(--color-text-secondary)]">{formatCrmDate(row.last_activity_at)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            <ul className="divide-y divide-[var(--color-border)] md:hidden">
              {rows.map((row) => (
                <li key={row.id} className="space-y-1 p-4">
                  <button type="button" onClick={() => setSelected(row.id)} className="text-left font-semibold text-[var(--color-text)]">
                    {row.name}
                    <span className="block font-mono text-[11px] text-[var(--color-text-secondary)]">{row.reference}</span>
                  </button>
                  <p className="flex flex-wrap gap-1">
                    {row.categories.map((slug) => (
                      <span key={slug} className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold capitalize ${categoryTone(slug)}`}>{slug}</span>
                    ))}
                  </p>
                  <p className="break-all text-xs text-[var(--color-text)]">{row.email ?? "No email recorded"}</p>
                  <p className="text-xs text-[var(--color-text-secondary)]">{row.phone}</p>
                  {canSeeLoyalty && <p className="text-xs font-semibold text-[var(--color-text)]">{formatPoints(row.points_balance)}</p>}
                </li>
              ))}
            </ul>

            <div className="flex items-center justify-between gap-3 border-t border-[var(--color-border)] px-5 py-3 text-xs text-[var(--color-text-secondary)]">
              <p>Page {meta.current_page} of {meta.last_page} · {meta.total} customer(s)</p>
              <div className="flex gap-1">
                <button type="button" disabled={meta.current_page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))} className="rounded-lg border border-[var(--color-border)] px-3 py-1.5 font-semibold text-[var(--color-text)] disabled:opacity-40">Previous</button>
                <button type="button" disabled={meta.current_page >= meta.last_page} onClick={() => setPage((current) => current + 1)} className="rounded-lg border border-[var(--color-border)] px-3 py-1.5 font-semibold text-[var(--color-text)] disabled:opacity-40">Next</button>
              </div>
            </div>
          </>
        )}
      </div>

      {selected !== null && (
        <CrmCustomerPanel
          customerId={selected}
          categories={categories}
          canManageCategories={canManageCategories}
          canManageNotes={canManageNotes}
          canViewHistory={canViewHistory}
          onClose={() => setSelected(null)}
          onChanged={() => void load()}
        />
      )}
    </div>
  );
}
