import { useCallback, useEffect, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import {
  CurrencyTotals,
  Definitions,
  ErrorBanner,
  Figure,
  LoadingState,
  PageHeader,
  Panel,
  PolicyBanner,
  StatusPill,
  apiMessage,
  buttonPrimary,
  buttonSecondary,
  formatMoney,
  humanize,
  inputClass,
} from "@/components/finance/FinanceUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import { financeApi, type OperationalSummary } from "@/lib/finance";

type GatewayVerifiedRow = OperationalSummary["receipts"]["gateway_verified"][number];

export default function AdminOperationalSummaryPage() {
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const canExport = hasAnyPermission(permissions, ["financials.reports.export"], user?.roles);

  const today = new Date();
  const [from, setFrom] = useState(new Date(today.getFullYear(), today.getMonth(), 1).toISOString().slice(0, 10));
  const [to, setTo] = useState(today.toISOString().slice(0, 10));
  const [summary, setSummary] = useState<OperationalSummary | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await financeApi.operationalSummary.get({ from, to });
      setSummary(response.data.data ?? null);
    } catch (caught) {
      setError(apiMessage(caught, "The operational summary could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [from, to]);

  useEffect(() => {
    void load();
  }, [load]);

  // The gateway rows arrive complete in one response, so the shared table sorts and pages them.
  const gatewayColumns: DataTableColumn<GatewayVerifiedRow>[] = [
    {
      key: "provider",
      label: "Provider",
      cardTitle: true,
      sortValue: (row) => row.provider,
      sortType: "text",
      render: (row) => <span className="font-medium">{humanize(row.provider)}</span>,
    },
    {
      key: "currency",
      label: "Currency",
      sortValue: (row) => row.currency,
      sortType: "reference",
      render: (row) => <span className="font-mono text-xs">{row.currency}</span>,
    },
    {
      key: "amount",
      label: "Verified amount",
      align: "right",
      sortValue: (row) => row.amount,
      sortType: "currency",
      render: (row) => <span className="tabular-nums">{formatMoney(row.amount, row.currency)}</span>,
    },
    {
      key: "receipts",
      label: "Receipts",
      align: "right",
      sortValue: (row) => row.receipt_count,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.receipt_count}</span>,
    },
    {
      key: "settlement",
      label: "Settlement",
      sortValue: () => "Not available",
      sortType: "status",
      render: () => <StatusPill label="Not available" tone="neutral" />,
    },
  ];

  return (
    <div className="space-y-4">
      <PageHeader
        title="Operational Financial Summary"
        subtitle="Operational measures from authoritative records. This is not a statutory profit-and-loss statement."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
            </button>
            {canExport && (
              <a className={buttonPrimary} href={financeApi.operationalSummary.exportUrl({ from, to })}>
                <Download className="h-4 w-4" /> Export CSV
              </a>
            )}
          </>
        }
      />

      <PolicyBanner
        title="No profit or loss figure is reported"
        lines={[
          "Receipts are cash received, not recognised revenue. An invoice is not proof of payment and a credit note is not a cash refund.",
          "There is no expense record in the application, so the cost side of any statement cannot be measured yet.",
          "Gateway verification is not provider settlement, and no bank settlement is recorded.",
        ]}
      />

      <Panel>
        <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
            From
            <input type="date" className={`${inputClass} mt-1`} value={from} onChange={(event) => setFrom(event.target.value)} />
          </label>
          <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
            To
            <input type="date" className={`${inputClass} mt-1`} value={to} onChange={(event) => setTo(event.target.value)} />
          </label>
        </div>
        {summary && <p className="mt-2 text-xs text-[var(--color-text-secondary)]">Reporting timezone: {summary.period.timezone}</p>}
      </Panel>

      {error && <ErrorBanner message={error} />}
      {loading && !summary && <LoadingState label="Building the operational summary…" />}

      {summary && (
        <>
          <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            <Panel>
              <h2 className="text-sm font-semibold text-[var(--color-text)]">Receipts received</h2>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Successful payments with a received timestamp in the period.</p>
              <div className="mt-2">
                <CurrencyTotals rows={summary.receipts.by_currency.map((row) => ({ currency: row.currency, amount: row.amount }))} empty="No receipts in this period" />
              </div>
            </Panel>

            <Panel>
              <h2 className="text-sm font-semibold text-[var(--color-text)]">Refunds by lifecycle state</h2>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Requested in the period. An approved refund is not money returned.</p>
              <div className="mt-2 space-y-1 text-sm">
                {Object.keys(summary.refunds.lifecycle).length === 0 && <p className="text-[var(--color-text-secondary)]">No refunds requested</p>}
                {Object.entries(summary.refunds.lifecycle).map(([status, rows]) => (
                  <div key={status} className="flex items-center justify-between gap-2">
                    <StatusPill label={humanize(status)} tone={status === "confirmed" ? "success" : status === "failed" ? "danger" : "neutral"} />
                    <span className="text-right">
                      {rows.map((row) => `${formatMoney(row.amount, row.currency)} (${row.refund_count})`).join(" · ")}
                    </span>
                  </div>
                ))}
              </div>
            </Panel>

            <Panel>
              <h2 className="text-sm font-semibold text-[var(--color-text)]">Credit notes issued</h2>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">A credit note reduces what a customer owes. It is not a refund.</p>
              <div className="mt-2">
                <CurrencyTotals rows={summary.credit_notes.issued.map((row) => ({ currency: row.currency, amount: row.amount }))} empty="No credit notes issued" />
              </div>
            </Panel>

            <Panel>
              <h2 className="text-sm font-semibold text-[var(--color-text)]">Outstanding receivables</h2>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">As at {summary.receivables.as_of}, using the canonical invoice balance rule.</p>
              <div className="mt-2">
                <CurrencyTotals rows={summary.receivables.currencies.map((row) => ({ currency: row.currency, amount: row.outstanding }))} empty="No outstanding invoices" />
              </div>
            </Panel>

            <Panel>
              <h2 className="text-sm font-semibold text-[var(--color-text)]">Recorded supplier obligations</h2>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Recorded claims in the period. No payment or settlement is recorded.</p>
              <div className="mt-2">
                <CurrencyTotals rows={summary.payables.currencies.map((row) => ({ currency: row.currency, amount: row.recorded_total }))} empty="No supplier invoices recorded" />
              </div>
            </Panel>

            <Panel>
              <h2 className="text-sm font-semibold text-[var(--color-text)]">Tax stored on issued invoices</h2>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Read from the tax already recorded. No rate is applied by Phase 25.</p>
              <div className="mt-2">
                <CurrencyTotals rows={summary.tax.by_currency.map((row) => ({ currency: row.currency, amount: row.tax_amount }))} empty="No tax recorded" />
              </div>
              {summary.tax.rates_observed.length > 0 && (
                <p className="mt-2 text-xs text-[var(--color-text-secondary)]">Rates observed on issued lines: {summary.tax.rates_observed.join(", ")}</p>
              )}
            </Panel>
          </div>

          <Panel>
            <h2 className="text-sm font-semibold text-[var(--color-text)]">Gateway verification is not settlement</h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{summary.receipts.provider_settlement.reason}</p>
            <DataTable
              columns={gatewayColumns}
              rows={summary.receipts.gateway_verified}
              rowKey={(row) => `${row.provider}-${row.currency}`}
              caption="Gateway-verified receipts"
              emptyLabel="No gateway-verified receipts in this period."
              defaultPageSize={DEFAULT_PAGE_SIZE}
            />
          </Panel>

          <Panel>
            <h2 className="text-sm font-semibold text-[var(--color-text)]">Not available in this application</h2>
            <p className="mt-1 text-xs text-[var(--color-text-secondary)]">These sections are blocked on an owner decision. They are never estimated.</p>
            <ul className="mt-3 grid gap-2 sm:grid-cols-2">
              {summary.not_available.map((row) => (
                <li key={row.section} className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3">
                  <div className="flex items-center justify-between gap-2">
                    <p className="text-sm font-semibold text-[var(--color-text)]">{row.section}</p>
                    <StatusPill label={row.decision} tone="warning" />
                  </div>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{row.reason}</p>
                </li>
              ))}
            </ul>
          </Panel>

          <div className="grid gap-3 sm:grid-cols-2">
            <Figure label="Period" value={`${summary.period.from} → ${summary.period.to}`} />
            <Figure label="Currency handling" value="Grouped by currency" hint="Totals are never summed across currencies." />
          </div>

          <Definitions definitions={summary.definitions} />
        </>
      )}
    </div>
  );
}
