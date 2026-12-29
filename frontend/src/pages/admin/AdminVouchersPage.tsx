import { useCallback, useEffect, useState } from "react";
import { AlertCircle, Plus, Receipt, RefreshCw, Ticket, X } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { can, CRM_PERMISSIONS, formatCrmDateTime, formatMoney } from "@/lib/crm";
import type { VoucherRedemptionRow, VoucherRow } from "@/types/crm";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";

interface VoucherResponse {
  data: VoucherRow[];
  meta: { current_page: number; last_page: number; total: number };
  policy: { apply_to_order_total: boolean; message: string };
}

const EMPTY_FORM = {
  code: "",
  name: "",
  discount_value: "",
  usage_limit_total: "50",
  usage_limit_per_customer: "1",
  minimum_order_value: "",
  starts_at: "",
  ends_at: "",
  is_active: false,
};

/**
 * Phase 20 — voucher administration (V3 owner approved).
 *
 * A voucher redemption is recorded against the order. It never changes
 * `orders.total` and never changes the amount charged by the payment gateway, so
 * this screen presents no "discounted total" anywhere.
 */
export default function AdminVouchersPage() {
  const restaurantName = useRestaurantName();
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const roles = user?.roles ?? [];
  const canView = can(permissions, roles, CRM_PERMISSIONS.marketingView) || can(permissions, roles, CRM_PERMISSIONS.vouchers);
  const canManage = can(permissions, roles, CRM_PERMISSIONS.vouchers);

  const [rows, setRows] = useState<VoucherRow[]>([]);
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 });
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [policy, setPolicy] = useState<{ apply_to_order_total: boolean; message: string } | null>(null);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState({ ...EMPTY_FORM });
  const [busy, setBusy] = useState(false);
  const [issueFor, setIssueFor] = useState<VoucherRow | null>(null);
  const [customerId, setCustomerId] = useState("");
  const [redemptionsFor, setRedemptionsFor] = useState<VoucherRow | null>(null);
  const [redemptions, setRedemptions] = useState<VoucherRedemptionRow[]>([]);

  useEffect(() => {
    document.title = `Vouchers | ${restaurantName} Admin`;
  }, [restaurantName]);

  const load = useCallback(async () => {
    if (!canView) return;
    setState("loading");
    setError("");
    try {
      const response = await api.get<VoucherResponse>("/admin/vouchers", {
        params: { page, per_page: pageSize, ...serverSortParams(sort) },
      });
      setRows(response.data.data);
      setMeta(response.data.meta);
      setPolicy(response.data.policy);
      setState("ready");
    } catch (cause) {
      const failure = cause as { response?: { status?: number } };
      setState("error");
      setError(failure.response?.status === 403 ? "You do not have permission to view vouchers." : "Vouchers could not be loaded.");
    }
  }, [canView, page, pageSize, sort]);

  useEffect(() => { void load(); }, [load]);

  const create = async () => {
    setBusy(true);
    setError("");
    setMessage("");
    try {
      await api.post("/admin/vouchers", {
        code: form.code,
        name: form.name || form.code,
        discount_value: Number(form.discount_value),
        usage_limit_total: Number(form.usage_limit_total),
        usage_limit_per_customer: Number(form.usage_limit_per_customer || 1),
        ...(form.minimum_order_value !== "" ? { minimum_order_value: Number(form.minimum_order_value) } : {}),
        ...(form.starts_at !== "" ? { starts_at: form.starts_at } : {}),
        ...(form.ends_at !== "" ? { ends_at: form.ends_at } : {}),
        is_active: form.is_active,
      });
      setMessage("Voucher created. It does not change any order total.");
      setShowForm(false);
      setForm({ ...EMPTY_FORM });
      await load();
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } };
      const firstError = failure.response?.data?.errors ? Object.values(failure.response.data.errors)[0]?.[0] : undefined;
      setError(failure.response?.status === 403 ? "Creating vouchers requires its own permission." : firstError ?? failure.response?.data?.message ?? "The voucher could not be created.");
    } finally {
      setBusy(false);
    }
  };

  const issue = async () => {
    if (!issueFor) return;
    setBusy(true);
    setError("");
    try {
      await api.post(`/admin/vouchers/${issueFor.id}/issue`, { customer_id: Number(customerId) });
      setMessage(`Voucher ${issueFor.code} issued.`);
      setIssueFor(null);
      setCustomerId("");
      await load();
    } catch (cause) {
      const failure = cause as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } };
      setError(failure.response?.data?.errors?.customer_id?.[0] ?? failure.response?.data?.message ?? "The voucher could not be issued.");
    } finally {
      setBusy(false);
    }
  };

  const openRedemptions = async (voucher: VoucherRow) => {
    setRedemptionsFor(voucher);
    try {
      const response = await api.get<{ data: VoucherRedemptionRow[] }>(`/admin/vouchers/${voucher.id}/redemptions`);
      setRedemptions(response.data.data);
    } catch {
      setRedemptions([]);
    }
  };

  const reverse = async (redemption: VoucherRedemptionRow) => {
    setBusy(true);
    try {
      await api.post(`/admin/vouchers/redemptions/${redemption.id}/reverse`, { reason: "Reversed by staff from the voucher register." });
      if (redemptionsFor) await openRedemptions(redemptionsFor);
      setMessage("Redemption reversed. No order total was changed.");
    } catch {
      setError("The redemption could not be reversed.");
    } finally {
      setBusy(false);
    }
  };

  const handlePageSizeChange = (size: PageSizeOption) => {
    setPageSize(size);
    setPage(1);
  };

  const handleSortChange = (next: SortState) => {
    setSort(next);
    setPage(1);
  };

  // The API sorts and paginates; `sortValue` only marks the headers it accepts as sort keys.
  const columns: DataTableColumn<VoucherRow>[] = [
    {
      key: "code",
      label: "Voucher",
      cardTitle: true,
      sortValue: (voucher) => voucher.code,
      sortType: "reference",
      render: (voucher) => (
        <>
          <p className="font-mono text-sm font-semibold text-[var(--color-text)]">{voucher.code}</p>
          <p className="text-xs text-[var(--color-text-secondary)]">{voucher.name}</p>
        </>
      ),
    },
    {
      key: "value",
      label: "Value",
      sortValue: (voucher) => voucher.discount_value,
      sortType: "currency",
      render: (voucher) => (
        <span className="text-xs text-[var(--color-text)]">{formatMoney(voucher.currency, voucher.discount_value)} fixed</span>
      ),
    },
    {
      key: "limits",
      label: "Limits",
      hideBelow: "md",
      sortValue: (voucher) => voucher.usage_limit_total,
      sortType: "number",
      render: (voucher) => (
        <span className="text-xs text-[var(--color-text-secondary)]">
          {voucher.usage_limit_total ?? "—"} total · {voucher.usage_limit_per_customer ?? "—"} per customer
        </span>
      ),
    },
    {
      key: "status",
      label: "Status",
      sortValue: (voucher) => voucher.is_active ? "Active" : "Inactive",
      sortType: "status",
      render: (voucher) => (
        <span className="text-xs font-semibold text-[var(--color-text)]">{voucher.is_active ? "Active" : "Inactive"}</span>
      ),
    },
    {
      key: "used",
      label: "Used",
      render: (voucher) => (
        <span className="text-xs text-[var(--color-text-secondary)]">
          {voucher.redeemed_count} / {voucher.issued_count} issued
        </span>
      ),
    },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (voucher) => (
        <div className="flex justify-end gap-1">
          <Tooltip label="View the recorded redemptions for this voucher">
            <button
              type="button"
              onClick={() => void openRedemptions(voucher)}
              className="rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-[11px] font-semibold text-[var(--color-text)]"
              aria-label={`View the recorded redemptions for voucher ${voucher.code}`}
            >
              Redemptions
            </button>
          </Tooltip>
          {canManage && (
            <Tooltip label="Issue this voucher to a customer">
              <button
                type="button"
                onClick={() => setIssueFor(voucher)}
                className="rounded-lg border border-[var(--color-border)] px-2.5 py-1.5 text-[11px] font-semibold text-[var(--color-text)]"
                aria-label={`Issue voucher ${voucher.code} to a customer`}
              >
                Issue
              </button>
            </Tooltip>
          )}
        </div>
      ),
    },
  ];

  if (!canView) {
    return (
      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-6">
        <h1 className="text-lg font-black text-[var(--color-text)]">Vouchers</h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">Your role does not include voucher access.</p>
      </section>
    );
  }

  return (
    <div className="space-y-4">
      <header className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div>
          <h1 className="flex items-center gap-2 text-xl font-black tracking-tight text-[var(--color-text)]">
            <Ticket size={20} className="text-[var(--brand-copper)]" /> Vouchers
          </h1>
          <p className="mt-1 max-w-3xl text-sm text-[var(--color-text-secondary)]">
            {policy?.message ?? "A voucher redemption is recorded against the order. Order totals and gateway amounts are never changed."}
          </p>
        </div>
        {canManage && (
          <button type="button" onClick={() => setShowForm((current) => !current)} className="btn-accent inline-flex items-center gap-2 px-4 py-2 text-sm font-semibold">
            <Plus size={15} /> New voucher
          </button>
        )}
      </header>

      {message && <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">{message}</p>}
      {error && <p role="alert" className="flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200"><AlertCircle size={16} /> {error}</p>}

      {showForm && canManage && (
        <section className="grid grid-cols-1 gap-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 sm:grid-cols-2 lg:grid-cols-3">
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Code
            <input value={form.code} onChange={(event) => setForm({ ...form, code: event.target.value.toUpperCase() })} maxLength={40} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
          </label>
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Name
            <input value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} maxLength={120} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
          </label>
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Fixed discount (GHS)
            <input type="number" min={0.01} step="0.01" value={form.discount_value} onChange={(event) => setForm({ ...form, discount_value: event.target.value })} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
          </label>
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Total usage limit
            <input type="number" min={1} value={form.usage_limit_total} onChange={(event) => setForm({ ...form, usage_limit_total: event.target.value })} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
          </label>
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Limit per customer
            <input type="number" min={1} value={form.usage_limit_per_customer} onChange={(event) => setForm({ ...form, usage_limit_per_customer: event.target.value })} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
          </label>
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Minimum order value
            <input type="number" min={0} step="0.01" value={form.minimum_order_value} onChange={(event) => setForm({ ...form, minimum_order_value: event.target.value })} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
          </label>
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Starts
            <input type="date" value={form.starts_at} onChange={(event) => setForm({ ...form, starts_at: event.target.value })} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
          </label>
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Ends
            <input type="date" value={form.ends_at} onChange={(event) => setForm({ ...form, ends_at: event.target.value })} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
          </label>
          <label className="flex items-center gap-2 self-end text-xs font-semibold text-[var(--color-text)]">
            <input type="checkbox" checked={form.is_active} onChange={(event) => setForm({ ...form, is_active: event.target.checked })} className="h-4 w-4" />
            Active
          </label>
          <div className="flex items-end gap-2 sm:col-span-2 lg:col-span-3">
            <button type="button" disabled={busy || form.code.trim() === "" || form.discount_value === ""} onClick={() => void create()} className="btn-accent px-4 py-2 text-sm font-semibold disabled:opacity-40">Create voucher</button>
            <button type="button" onClick={() => setShowForm(false)} className="btn-ghost px-4 py-2 text-sm font-semibold">Cancel</button>
          </div>
        </section>
      )}

      <DataTable
        columns={columns}
        rows={rows}
        rowKey={(voucher) => voucher.id}
        caption={`${restaurantName} voucher register`}
        loading={state === "loading"}
        emptyLabel={`No ${restaurantName} vouchers yet. Create a voucher and issue it to a named customer.`}
        server={{
          page,
          pageCount: meta.last_page,
          total: meta.total,
          pageSize,
          sort,
          onPage: setPage,
          onPageSizeChange: handlePageSizeChange,
          onSort: handleSortChange,
          busy: state === "loading",
        }}
        footer={
          <div className="flex items-center justify-between text-xs text-[var(--color-text-secondary)]">
            <p>{meta.total} voucher(s) · totals are never discounted by a voucher</p>
            <Tooltip label="Refresh the voucher register">
              <button type="button" onClick={() => void load()} aria-label="Refresh the voucher register" className="text-[var(--color-text-secondary)] hover:text-[var(--color-text)]">
                <RefreshCw size={14} />
              </button>
            </Tooltip>
          </div>
        }
      />

      {issueFor && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4">
          <div role="dialog" aria-modal="true" aria-labelledby="issue-title" className="w-full max-w-md rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5">
            <div className="flex items-start justify-between">
              <h2 id="issue-title" className="text-base font-bold text-[var(--color-text)]">Issue {issueFor.code}</h2>
              <Tooltip label="Close the issue voucher dialog">
                <button type="button" onClick={() => setIssueFor(null)} aria-label="Close the issue voucher dialog" className="text-[var(--color-text-secondary)]"><X size={18} /></button>
              </Tooltip>
            </div>
            <label htmlFor="issue-customer" className="mt-3 block text-xs font-semibold text-[var(--color-text-secondary)]">Customer ID</label>
            <input id="issue-customer" type="number" min={1} value={customerId} onChange={(event) => setCustomerId(event.target.value)} className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm text-[var(--color-text)]" />
            <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">Vouchers are issued to named customers only; there are no public codes.</p>
            <div className="mt-4 flex justify-end gap-2">
              <button type="button" onClick={() => setIssueFor(null)} className="btn-ghost px-3 py-2 text-sm font-semibold">Cancel</button>
              <button type="button" disabled={busy || customerId === ""} onClick={() => void issue()} className="btn-accent px-3 py-2 text-sm font-semibold disabled:opacity-40">Issue voucher</button>
            </div>
          </div>
        </div>
      )}

      {redemptionsFor && (
        <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/60 p-4">
          <div role="dialog" aria-modal="true" aria-labelledby="redemptions-title" className="my-8 w-full max-w-2xl overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)]">
            <div className="flex items-start justify-between border-b border-[var(--color-border)] p-5">
              <div>
                <h2 id="redemptions-title" className="flex items-center gap-2 text-base font-bold text-[var(--color-text)]"><Receipt size={16} /> {redemptionsFor.code} redemptions</h2>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Recorded redemptions only. No order total or gateway amount was changed.</p>
              </div>
              <Tooltip label="Close the redemption list">
                <button type="button" onClick={() => setRedemptionsFor(null)} aria-label="Close the redemption list" className="text-[var(--color-text-secondary)]"><X size={18} /></button>
              </Tooltip>
            </div>
            <div className="max-h-[60vh] overflow-y-auto p-5">
              {redemptions.length === 0 ? (
                <p className="text-sm text-[var(--color-text-secondary)]">No redemptions recorded for this voucher.</p>
              ) : (
                <ul className="divide-y divide-[var(--color-border)]">
                  {redemptions.map((redemption) => (
                    <li key={redemption.id} className="flex flex-wrap items-center justify-between gap-2 py-3 text-sm">
                      <span>
                        <span className="font-semibold text-[var(--color-text)]">{redemption.customer?.name ?? "Customer"}</span>
                        <span className="ml-2 text-xs text-[var(--color-text-secondary)]">order #{redemption.subject_id} · {formatCrmDateTime(redemption.applied_at)}</span>
                      </span>
                      <span className="flex items-center gap-2 text-xs">
                        <span className="font-semibold text-[var(--color-text)]">{formatMoney(redemption.currency, redemption.discount_amount)}</span>
                        <span className="capitalize text-[var(--color-text-secondary)]">{redemption.status}</span>
                        {canManage && redemption.status === "applied" && (
                          <button type="button" disabled={busy} onClick={() => void reverse(redemption)} className="rounded-lg border border-[var(--color-border)] px-2 py-1 font-semibold text-[var(--color-text)] disabled:opacity-40">Reverse</button>
                        )}
                      </span>
                    </li>
                  ))}
                </ul>
              )}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
