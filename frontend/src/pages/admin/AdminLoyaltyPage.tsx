import { useCallback, useEffect, useState } from "react";
import { AlertCircle, Coins, Loader2, Save, Search, Sparkles, X } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { can, CRM_PERMISSIONS, ENTRY_TYPE_LABELS, formatCrmDateTime, formatMoney, formatPoints } from "@/lib/crm";
import type { LoyaltyAccountRow, LoyaltyEntry, LoyaltyRewardRow, LoyaltySettings } from "@/types/crm";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { useRestaurantName } from "@/hooks/useRestaurantName";

type Tab = "programme" | "balances" | "rewards";

/**
 * Phase 20 — loyalty programme administration.
 *
 * The earning rate is read from and written to the backend; a change applies to
 * future receipts only and is audited. Redemption is shown as unavailable
 * because the reward catalogue has not been approved (L8).
 */
export default function AdminLoyaltyPage() {
  const restaurantName = useRestaurantName();
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const roles = user?.roles ?? [];
  const canView = can(permissions, roles, CRM_PERMISSIONS.loyaltyView);
  const canManage = can(permissions, roles, CRM_PERMISSIONS.loyaltyManage);
  const canLedger = can(permissions, roles, CRM_PERMISSIONS.loyaltyLedger);
  const canRewards = can(permissions, roles, CRM_PERMISSIONS.loyaltyRewards);

  const [tab, setTab] = useState<Tab>("programme");
  const [settings, setSettings] = useState<LoyaltySettings | null>(null);
  const [rate, setRate] = useState("");
  const [enabled, setEnabled] = useState(true);
  const [includeDelivery, setIncludeDelivery] = useState(false);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [error, setError] = useState("");
  const [message, setMessage] = useState("");
  const [busy, setBusy] = useState(false);

  const [accounts, setAccounts] = useState<LoyaltyAccountRow[]>([]);
  const [search, setSearch] = useState("");
  const [ledgerFor, setLedgerFor] = useState<LoyaltyAccountRow | null>(null);
  const [entries, setEntries] = useState<LoyaltyEntry[]>([]);
  const [ledgerState, setLedgerState] = useState<"idle" | "loading" | "ready" | "error">("idle");
  const [rewards, setRewards] = useState<LoyaltyRewardRow[]>([]);

  useEffect(() => {
    document.title = `Loyalty | ${restaurantName} Admin`;
  }, [restaurantName]);

  const loadSettings = useCallback(async () => {
    if (!canView) return;
    setState("loading");
    setError("");
    try {
      const response = await api.get<{ data: LoyaltySettings }>("/admin/loyalty/settings");
      setSettings(response.data.data);
      setRate(response.data.data.points_per_unit);
      setEnabled(response.data.data.is_enabled);
      setIncludeDelivery(response.data.data.include_delivery_fee);
      setState("ready");
    } catch {
      setState("error");
      setError("The loyalty configuration could not be loaded.");
    }
  }, [canView]);

  const loadAccounts = useCallback(async () => {
    if (!canView) return;
    try {
      const response = await api.get<{ data: LoyaltyAccountRow[] }>("/admin/loyalty/accounts", { params: { search: search.trim() } });
      setAccounts(response.data.data);
    } catch {
      setAccounts([]);
    }
  }, [canView, search]);

  useEffect(() => { void loadSettings(); }, [loadSettings]);
  useEffect(() => { if (tab === "balances") void loadAccounts(); }, [tab, loadAccounts]);
  useEffect(() => {
    if (tab !== "rewards" || !canRewards) return;
    api.get<{ data: LoyaltyRewardRow[] }>("/admin/loyalty/rewards").then((response) => setRewards(response.data.data)).catch(() => setRewards([]));
  }, [tab, canRewards]);

  const save = async () => {
    setBusy(true);
    setError("");
    setMessage("");
    try {
      const response = await api.put<{ data: LoyaltySettings }>("/admin/loyalty/settings", {
        points_per_unit: rate,
        is_enabled: enabled,
        include_delivery_fee: includeDelivery,
      });
      setSettings(response.data.data);
      setMessage("Loyalty configuration saved. Existing points are unchanged; the new rate applies to future receipts.");
    } catch (cause) {
      const failure = cause as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } };
      setError(
        failure.response?.status === 403
          ? "You do not have permission to change the loyalty configuration."
          : failure.response?.data?.errors?.points_per_unit?.[0] ?? failure.response?.data?.message ?? "The configuration could not be saved.",
      );
    } finally {
      setBusy(false);
    }
  };

  const openLedger = async (account: LoyaltyAccountRow) => {
    setLedgerFor(account);
    setLedgerState("loading");
    try {
      const response = await api.get<{ data: { entries: LoyaltyEntry[] } }>(`/admin/loyalty/accounts/${account.customer_id}`);
      setEntries(response.data.data.entries);
      setLedgerState("ready");
    } catch {
      setEntries([]);
      setLedgerState("error");
    }
  };

  // The whole account list is loaded at once, so the shared table sorts and pages it.
  const accountColumns: DataTableColumn<LoyaltyAccountRow>[] = [
    {
      key: "customer",
      label: "Customer",
      cardTitle: true,
      sortValue: (account) => account.customer?.name ?? `Customer ${account.customer_id}`,
      sortType: "text",
      render: (account) => (
        <>
          <p className="font-semibold text-[var(--color-text)]">
            {account.customer?.name ?? `Customer ${account.customer_id}`}
          </p>
          <p className="text-xs text-[var(--color-text-secondary)]">{account.customer?.phone}</p>
        </>
      ),
    },
    {
      key: "points_balance",
      label: "Balance",
      sortValue: (account) => account.points_balance,
      sortType: "number",
      render: (account) => (
        <span className="font-semibold text-[var(--color-text)]">{formatPoints(account.points_balance)}</span>
      ),
    },
    {
      key: "lifetime_earned",
      label: "Earned",
      sortValue: (account) => account.lifetime_earned,
      sortType: "number",
      render: (account) => <span className="text-xs text-[var(--color-text)]">{formatPoints(account.lifetime_earned)}</span>,
    },
    {
      key: "lifetime_reversed",
      label: "Reversed",
      sortValue: (account) => account.lifetime_reversed,
      sortType: "number",
      render: (account) => <span className="text-xs text-[var(--color-text)]">{formatPoints(account.lifetime_reversed)}</span>,
    },
    {
      key: "actions",
      label: "Ledger",
      align: "right",
      cardActions: true,
      render: (account) => (
        <Tooltip label="View the points ledger for this customer">
          <button
            type="button"
            disabled={!canLedger}
            onClick={() => void openLedger(account)}
            className="rounded-lg border border-[var(--color-border)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text)] disabled:opacity-40"
            aria-label={`View the points ledger for ${account.customer?.name ?? `customer ${account.customer_id}`}`}
          >
            View ledger
          </button>
        </Tooltip>
      ),
    },
  ];

  if (!canView) {
    return (
      <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-6">
        <h1 className="text-lg font-black text-[var(--color-text)]">Loyalty programme</h1>
        <p className="mt-2 text-sm text-[var(--color-text-secondary)]">Your role does not include the loyalty permission.</p>
      </section>
    );
  }

  return (
    <div className="space-y-4">
      <header>
        <h1 className="flex items-center gap-2 text-xl font-black tracking-tight text-[var(--color-text)]">
          <Coins size={20} className="text-[var(--brand-copper)]" /> Loyalty programme
        </h1>
        <p className="mt-1 max-w-3xl text-sm text-[var(--color-text-secondary)]">
          Points are earned on eligible, verified receipts at the approved rate. The ledger is append-only and separate from customer credit;
          points are never money. Rate changes apply prospectively and never rewrite a historical award.
        </p>
      </header>

      <nav aria-label="Loyalty areas" className="flex gap-2 overflow-x-auto pb-1">
        {([
          ["programme", "Programme"],
          ["balances", "Customer balances"],
          ["rewards", "Rewards"],
        ] as [Tab, string][]).map(([key, label]) => (
          <button
            key={key}
            type="button"
            onClick={() => setTab(key)}
            aria-current={tab === key ? "page" : undefined}
            className={`min-h-10 whitespace-nowrap rounded-xl px-3 text-sm font-semibold ${tab === key ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"}`}
          >
            {label}
          </button>
        ))}
      </nav>

      {message && (
        <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">{message}</p>
      )}
      {error && (
        <p role="alert" className="flex items-center gap-2 rounded-xl border border-rose-200 bg-rose-50 p-3 text-sm text-rose-800 dark:border-rose-900 dark:bg-rose-950/40 dark:text-rose-200">
          <AlertCircle size={16} /> {error}
        </p>
      )}

      {tab === "programme" && (
        <section className="space-y-4 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5">
          {state === "loading" && <p role="status" className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 size={16} className="animate-spin" /> Loading configuration…</p>}
          {state === "error" && (
            <button type="button" onClick={() => void loadSettings()} className="text-sm font-semibold text-[var(--color-danger)] underline">Retry</button>
          )}
          {state === "ready" && settings && (
            <>
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                  <label htmlFor="loyalty-rate" className="block text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
                    Points per {settings.currency} 1.00
                  </label>
                  <input
                    id="loyalty-rate"
                    type="number"
                    min={0}
                    max={1000}
                    step="0.0001"
                    value={rate}
                    disabled={!canManage}
                    onChange={(event) => setRate(event.target.value)}
                    className="mt-1 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm font-semibold text-[var(--color-text)] disabled:opacity-60"
                  />
                  <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">
                    Approved default: 10 points per {settings.currency} 1.00 of eligible verified receipts. Points are floored to whole points.
                  </p>
                </div>
                <dl className="space-y-2 text-sm">
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Earning basis</dt><dd className="font-semibold text-[var(--color-text)]">Verified receipt</dd></div>
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Earning scope</dt><dd className="text-[var(--color-text)]">{settings.earning_scope.join(", ")}</dd></div>
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Delivery fee eligible</dt><dd className="text-[var(--color-text)]">{settings.include_delivery_fee ? "Yes" : "No"}</dd></div>
                  <div className="flex justify-between gap-2"><dt className="text-[var(--color-text-secondary)]">Expiry</dt><dd className="text-[var(--color-text)]">{settings.expiry_months ? `${settings.expiry_months} months` : "Never"}</dd></div>
                </dl>
              </div>

              <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:gap-6">
                <label className="inline-flex items-center gap-2 text-sm text-[var(--color-text)]">
                  <input type="checkbox" checked={enabled} disabled={!canManage} onChange={(event) => setEnabled(event.target.checked)} className="h-4 w-4" />
                  Award points on eligible receipts
                </label>
                <label className="inline-flex items-center gap-2 text-sm text-[var(--color-text)]">
                  <input type="checkbox" checked={includeDelivery} disabled={!canManage} onChange={(event) => setIncludeDelivery(event.target.checked)} className="h-4 w-4" />
                  Include the delivery fee as eligible spend
                </label>
              </div>

              {canManage ? (
                <button type="button" onClick={() => void save()} disabled={busy} className="btn-accent inline-flex items-center gap-2 px-4 py-2 text-sm font-semibold disabled:opacity-40">
                  <Save size={15} /> Save configuration
                </button>
              ) : (
                <p className="text-xs text-[var(--color-text-secondary)]">Changing the rate requires the “Manage Loyalty Programme” permission.</p>
              )}

              <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
                <p className="text-xs font-semibold text-[var(--color-text)]">Last change</p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                  {settings.updated_at ? `${formatCrmDateTime(settings.updated_at)}${settings.updated_by ? ` · ${settings.updated_by}` : ""}` : "Not changed since the programme was configured."}
                </p>
                {settings.history.length > 0 && (
                  <ul className="mt-2 space-y-1 text-[11px] text-[var(--color-text-secondary)]">
                    {settings.history.slice(0, 5).map((entry, index) => (
                      <li key={index}>
                        {formatCrmDateTime(entry.changed_at)} · {entry.changed_by ?? "System"} · previous {JSON.stringify(entry.previous)} → new {JSON.stringify(entry.new)}
                      </li>
                    ))}
                  </ul>
                )}
              </div>

              <div className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                <p className="font-semibold">
                  {settings.redemption?.message ?? "Reward redemption is not available. The reward catalogue has not been approved (decision L8)."}
                </p>
              </div>
            </>
          )}
        </section>
      )}

      {tab === "balances" && (
        <section className="space-y-3">
          <div className="relative">
            <Search size={18} className="absolute left-3.5 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
            <input
              type="search"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
              placeholder="Search a customer by name, email or phone…"
              aria-label="Search loyalty accounts"
              className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] py-2 pl-10 pr-4 text-sm text-[var(--color-text)]"
            />
          </div>
          <DataTable
            columns={accountColumns}
            rows={accounts}
            rowKey={(account) => account.customer_id}
            caption={`${restaurantName} customer loyalty balances`}
            emptyLabel={`No ${restaurantName} loyalty accounts to show yet.`}
            defaultPageSize={10}
          />
        </section>
      )}

      {tab === "rewards" && (
        <section className="space-y-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5">
          <h2 className="flex items-center gap-2 text-sm font-bold text-[var(--color-text)]"><Sparkles size={15} className="text-[var(--brand-copper)]" /> Reward catalogue</h2>
          <p className="text-xs text-[var(--color-text-secondary)]">
            Rewards may be recorded for preparation but every one stays inactive, and no customer can redeem points, until the owner approves the
            catalogue and its rules (decision L8). The backend rejects a redemption attempt.
          </p>
          {!canRewards ? (
            <p className="text-xs text-[var(--color-text-secondary)]">Your role cannot view the reward catalogue.</p>
          ) : rewards.length === 0 ? (
            <p className="text-xs text-[var(--color-text-secondary)]">No rewards recorded.</p>
          ) : (
            <ul className="divide-y divide-[var(--color-border)] rounded-xl border border-[var(--color-border)]">
              {rewards.map((reward) => (
                <li key={reward.id} className="flex items-center justify-between gap-2 px-3 py-2 text-sm">
                  <span className="font-semibold text-[var(--color-text)]">{reward.name}</span>
                  <span className="text-xs text-[var(--color-text-secondary)]">{formatPoints(reward.points_cost)} · inactive</span>
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      {ledgerFor && (
        <div className="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-black/60 p-4 backdrop-blur-xs">
          <div role="dialog" aria-modal="true" aria-labelledby="ledger-title" className="my-8 w-full max-w-3xl overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-xl">
            <div className="flex items-start justify-between gap-3 border-b border-[var(--color-border)] p-5">
              <div>
                <h2 id="ledger-title" className="text-lg font-bold text-[var(--color-text)]">{ledgerFor.customer?.name ?? "Customer"} — points ledger</h2>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Append-only. A correction is a new entry, never an edit.</p>
              </div>
              <Tooltip label="Close the points ledger">
                <button type="button" onClick={() => setLedgerFor(null)} aria-label="Close the points ledger" className="text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"><X size={20} /></button>
              </Tooltip>
            </div>
            <div className="max-h-[65vh] overflow-y-auto p-5">
              {ledgerState === "loading" && <p role="status" className="text-sm text-[var(--color-text-secondary)]">Loading ledger…</p>}
              {ledgerState === "error" && <p role="alert" className="text-sm text-[var(--color-danger)]">The ledger could not be loaded.</p>}
              {ledgerState === "ready" && entries.length === 0 && <p className="text-sm text-[var(--color-text-secondary)]">No ledger entries for this customer.</p>}
              {ledgerState === "ready" && entries.length > 0 && (
                <ul className="divide-y divide-[var(--color-border)]">
                  {entries.map((entry) => (
                    <li key={entry.id} className="py-3 text-sm">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <span className="font-semibold text-[var(--color-text)]">{ENTRY_TYPE_LABELS[entry.entry_type] ?? entry.entry_type}</span>
                        <span className={`font-mono font-bold ${entry.points < 0 ? "text-[var(--color-danger)]" : "text-[var(--color-success)]"}`}>
                          {entry.points > 0 ? "+" : ""}{entry.points}
                        </span>
                      </div>
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        {entry.eligible_amount ? `${formatMoney(entry.currency, entry.eligible_amount)} × ${entry.earning_rate} · ` : ""}
                        balance after {entry.balance_after} · {formatCrmDateTime(entry.created_at)}
                      </p>
                      {entry.source_reference && <p className="text-[11px] text-[var(--color-text-secondary)]">Receipt {entry.source_reference}</p>}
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
