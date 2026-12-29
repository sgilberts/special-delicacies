import { useCallback, useEffect, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { apiMessage } from "@/lib/inventory";
import {
  ErrorBanner,
  LoadingState,
  PageHeader,
  Panel,
  StatCard,
  StatusPill,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import { Metric, WarningsPanel } from "@/components/intelligence/IntelligenceUi";
import { HORIZON_OPTIONS, downloadIntelligenceExport, type PurchasingResult, type PurchasingSuggestion } from "@/lib/intelligence";

// Phase 27 — advisory purchasing suggestions. Nothing here raises a
// requisition or a purchase order; procurement records stay authoritative.

export default function AdminPurchasingSuggestionsPage() {
  const { user } = useAuth();
  const [horizon, setHorizon] = useState(14);
  const [data, setData] = useState<PurchasingResult | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [exporting, setExporting] = useState(false);

  const canExport = hasAnyPermission(
    user?.permissions ?? [],
    ["business_intelligence.forecasts.export"],
    user?.roles,
  );

  const exportCsv = async () => {
    setExporting(true);
    setError("");
    try {
      await downloadIntelligenceExport("/admin/intelligence/purchasing-suggestions/export", { horizon_days: horizon });
    } catch (cause) {
      setError(apiMessage(cause, "The purchasing suggestions export could not be downloaded."));
    } finally {
      setExporting(false);
    }
  };

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.post("/admin/intelligence/purchasing-suggestions", { horizon_days: horizon });
      setData(response.data.data ?? null);
    } catch (cause) {
      setError(apiMessage(cause, "Purchasing suggestions could not be generated."));
    } finally {
      setLoading(false);
    }
  }, [horizon]);

  useEffect(() => {
    void load();
  }, [load]);

  // The suggestions arrive complete in one response, so the shared table sorts and pages them.
  const suggestionColumns: DataTableColumn<PurchasingSuggestion>[] = [
    {
      key: "ingredient",
      label: "Ingredient",
      cardTitle: true,
      sortValue: (row) => row.name,
      sortType: "text",
      render: (row) => (
        <>
          <span className="font-medium">{row.name}</span>
          <span className="block text-[11px] text-[var(--color-text-secondary)]">
            {row.sku} · {row.base_unit ?? "unit not set"}
          </span>
          {row.below_minimum && (
            <span className="mt-1 block">
              <StatusPill label="Below minimum" tone="warning" />
            </span>
          )}
        </>
      ),
    },
    {
      key: "expected_requirement",
      label: "Expected requirement",
      align: "right",
      sortValue: (row) => row.expected_requirement,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.expected_requirement}</span>,
    },
    {
      key: "available",
      label: "Available",
      align: "right",
      sortValue: (row) => row.available_stock,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.available_stock}</span>,
    },
    {
      key: "incoming",
      label: "Incoming",
      align: "right",
      sortValue: (row) => row.incoming_stock,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.incoming_stock}</span>,
    },
    {
      key: "suggested_quantity",
      label: "Suggested quantity",
      align: "right",
      sortValue: (row) => row.suggested_quantity,
      sortType: "number",
      render: (row) => <span className="font-semibold tabular-nums text-[var(--color-accent)]">{row.suggested_quantity}</span>,
    },
    {
      key: "days_of_cover",
      label: "Days of cover",
      align: "right",
      sortValue: (row) => row.days_of_cover,
      sortType: "number",
      render: (row) => <span className="tabular-nums">{row.days_of_cover === null ? "—" : `${row.days_of_cover} days`}</span>,
    },
    {
      key: "suppliers",
      label: "Suppliers",
      hideBelow: "lg",
      sortValue: (row) => row.suppliers.map((supplier) => supplier.name).join(", "),
      sortType: "text",
      render: (row) => (
        <>
          {row.suppliers.length === 0 ? (
            <span className="text-[var(--color-text-secondary)]">No supplier linked</span>
          ) : (
            row.suppliers.map((supplier) => supplier.name).join(", ")
          )}
          <span className="block text-[11px] text-[var(--color-text-secondary)]">{row.supplier_lead_time.message}</span>
        </>
      ),
    },
  ];

  return (
    <div>
      <PageHeader
        title="Purchasing suggestions"
        subtitle="Advisory quantities based on forecast requirement, stock cover and recorded lead times. Procurement approval stays with you."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
            </button>
            {canExport && (
              <button type="button" className={buttonPrimary} onClick={() => void exportCsv()} disabled={exporting || loading}>
                {exporting ? <Loader2 className="h-4 w-4 animate-spin" /> : <Download className="h-4 w-4" />} Export CSV
              </button>
            )}
          </>
        }
      />

      <ErrorBanner message={error} />

      <Panel className="mb-4">
        <label className="block text-xs font-semibold text-[var(--color-text-secondary)]">
          Cover horizon
          <select className={`${inputClass} mt-1 max-w-xs`} value={horizon} onChange={(event) => setHorizon(Number(event.target.value))} disabled={loading}>
            {HORIZON_OPTIONS.map((option) => (
              <option key={option} value={option}>{option} days</option>
            ))}
          </select>
        </label>
      </Panel>

      {loading && !data ? <LoadingState label="Comparing demand with stock cover…" /> : null}

      {data && (
        <>
          <WarningsPanel warnings={data.warnings} />

          <div className="mb-4 grid gap-3 sm:grid-cols-2">
            <StatCard label="Suggested items" value={data.summary.suggestions} hint={`${data.window.from} to ${data.window.to}`} />
            <StatCard
              label="Below minimum stock"
              value={data.summary.below_minimum}
              tone={data.summary.below_minimum > 0 ? "warning" : "success"}
              hint="Ingredients already under their recorded minimum"
            />
          </div>

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Suggested purchases</h2>
            <DataTable
              columns={suggestionColumns}
              rows={data.suggestions}
              rowKey={(row) => row.stock_item_id}
              caption="Suggested purchases"
              emptyLabel="Current stock and incoming deliveries cover the forecast requirement for this horizon."
              defaultPageSize={DEFAULT_PAGE_SIZE}
            />
          </Panel>

          {data.suggestions.length > 0 && (
            <Panel className="mb-4">
              <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">How each quantity was reached</h2>
              <ul className="space-y-2 text-xs">
                {data.suggestions.map((row) => (
                  <li key={row.stock_item_id} className="rounded-xl border border-[var(--color-border)] px-3 py-2">
                    <span className="font-semibold text-[var(--color-text)]">{row.name}</span>
                    <span className="block text-[var(--color-text-secondary)]">
                      {row.explanation.filter(Boolean).join(" · ") || row.advisory}
                    </span>
                  </li>
                ))}
              </ul>
            </Panel>
          )}

          <Panel className="mb-4">
            <h2 className="mb-2 text-sm font-bold text-[var(--color-text)]">Safeguards</h2>
            <ul className="list-disc space-y-1 pl-4 text-xs text-[var(--color-text-secondary)]">
              {data.safeguards.map((line) => (
                <li key={line}>{line}</li>
              ))}
            </ul>
          </Panel>

          {data.run && (
            <Panel>
              <div className="grid gap-2 sm:grid-cols-2">
                <Metric label="Forecast run" value={data.run.reference} />
                <Metric label="Generated" value={data.generated_at} />
              </div>
            </Panel>
          )}
        </>
      )}
    </div>
  );
}
