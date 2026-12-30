import { useCallback, useEffect, useMemo, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useCollection } from "@/hooks/useCollection";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import {
  ErrorBanner,
  Figure,
  PageHeader,
  Panel,
  PolicyBanner,
  StatusPill,
  Tabs,
  apiMessage,
  buttonPrimary,
  buttonSecondary,
  formatDate,
  formatMoney,
  inputClass,
} from "@/components/finance/FinanceUi";
import { financeApi, type PayablesSummary, type SupplierInvoiceRow, type SupplierTotalRow } from "@/lib/finance";

type View = "invoices" | "suppliers";

/**
 * A supplier total is one supplier in one currency, so it carries no single
 * `id`. This register is read-only, so the cache only ever holds the rows.
 */
type CachedSupplierTotal = SupplierTotalRow & { id: number };

export default function AdminPayablesPage() {
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const canExport = hasAnyPermission(permissions, ["financials.reports.export"], user?.roles);

  const [summary, setSummary] = useState<PayablesSummary | null>(null);
  const [summaryLoading, setSummaryLoading] = useState(true);
  const [summaryError, setSummaryError] = useState("");
  const [view, setView] = useState<View>("invoices");
  const [search, setSearch] = useState("");

  // Both registers are read once into the browser cache; paging, sorting and
  // searching then happen in the browser, so switching tab, page, page size or
  // search term never sends another list request.
  const {
    rows: invoices,
    loading: invoicesLoading,
    error: invoicesError,
    refresh: refreshInvoices,
  } = useCollection<SupplierInvoiceRow>("/admin/financials/payables");
  const {
    rows: suppliers,
    loading: suppliersLoading,
    error: suppliersError,
    refresh: refreshSuppliers,
  } = useCollection<CachedSupplierTotal>("/admin/financials/payables/suppliers");

  const loadSummary = useCallback(async () => {
    setSummaryLoading(true);
    setSummaryError("");
    try {
      const response = await financeApi.payables.summary({});
      setSummary(response.data.data ?? null);
    } catch (caught) {
      setSummaryError(apiMessage(caught, "The payables summary could not be loaded."));
    } finally {
      setSummaryLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadSummary();
  }, [loadSummary]);

  const reload = () => {
    void refreshInvoices();
    void refreshSuppliers();
    void loadSummary();
  };

  const visibleInvoices = useMemo(() => {
    const term = search.trim().toLowerCase();
    if (!term) return invoices;
    return invoices.filter((invoice) =>
      [invoice.reference, invoice.invoice_number, invoice.supplier]
        .some((value) => (value ?? "").toLowerCase().includes(term)),
    );
  }, [invoices, search]);

  const visibleSuppliers = useMemo(() => {
    const term = search.trim().toLowerCase();
    if (!term) return suppliers;
    return suppliers.filter((supplier) =>
      [supplier.supplier, supplier.currency].some((value) => (value ?? "").toLowerCase().includes(term)),
    );
  }, [suppliers, search]);

  const invoiceColumns: DataTableColumn<SupplierInvoiceRow>[] = [
    {
      key: "reference",
      label: "Reference",
      cardTitle: true,
      sortValue: (invoice) => invoice.reference,
      sortType: "reference",
      render: (invoice) => <span className="font-mono text-xs">{invoice.reference}</span>,
    },
    {
      key: "supplier",
      label: "Supplier",
      sortValue: (invoice) => invoice.supplier,
      sortType: "text",
      render: (invoice) => invoice.supplier,
    },
    {
      key: "invoice_number",
      label: "Supplier invoice",
      hideBelow: "md",
      sortValue: (invoice) => invoice.invoice_number,
      sortType: "text",
      render: (invoice) => invoice.invoice_number,
    },
    {
      key: "invoice_date",
      label: "Invoice date",
      hideBelow: "md",
      sortValue: (invoice) => invoice.invoice_date ?? null,
      sortType: "date",
      render: (invoice) => formatDate(invoice.invoice_date),
    },
    {
      key: "due_date",
      label: "Due",
      hideBelow: "lg",
      sortValue: (invoice) => invoice.due_date ?? null,
      sortType: "date",
      render: (invoice) => (
        <>
          {formatDate(invoice.due_date)}
          {invoice.due_passed && <span className="ml-1 text-xs text-[var(--color-danger)]">past due</span>}
        </>
      ),
    },
    {
      key: "amount",
      label: "Recorded amount",
      align: "right",
      sortValue: (invoice) => invoice.amount,
      sortType: "currency",
      render: (invoice) => (
        <span className="font-semibold tabular-nums">{formatMoney(invoice.amount, invoice.currency)}</span>
      ),
    },
    {
      key: "procurement",
      label: "Procurement",
      hideBelow: "xl",
      sortValue: (invoice) => invoice.purchase_order_reference ?? null,
      sortType: "reference",
      render: (invoice) => (
        <>
          {invoice.purchase_order_reference ?? "—"}
          {invoice.goods_receipt_reference ? ` · ${invoice.goods_receipt_reference}` : ""}
        </>
      ),
    },
    {
      key: "settlement",
      label: "Settlement",
      render: () => <StatusPill label="Not recorded" tone="neutral" />,
    },
  ];

  const supplierColumns: DataTableColumn<CachedSupplierTotal>[] = [
    {
      key: "supplier",
      label: "Supplier",
      cardTitle: true,
      sortValue: (supplier) => supplier.supplier,
      sortType: "text",
      render: (supplier) => supplier.supplier,
    },
    {
      key: "currency",
      label: "Currency",
      sortValue: (supplier) => supplier.currency,
      sortType: "text",
      render: (supplier) => supplier.currency,
    },
    {
      key: "invoices",
      label: "Invoices",
      align: "right",
      sortValue: (supplier) => supplier.invoice_count,
      sortType: "number",
      render: (supplier) => <span className="tabular-nums">{supplier.invoice_count}</span>,
    },
    {
      key: "recorded_total",
      label: "Recorded total",
      align: "right",
      sortValue: (supplier) => supplier.recorded_total,
      sortType: "currency",
      render: (supplier) => (
        <span className="font-semibold tabular-nums">{formatMoney(supplier.recorded_total, supplier.currency)}</span>
      ),
    },
    {
      key: "due_passed_total",
      label: "Past due date",
      align: "right",
      sortValue: (supplier) => supplier.due_passed_total,
      sortType: "currency",
      render: (supplier) => (
        <span className="tabular-nums">{formatMoney(supplier.due_passed_total, supplier.currency)}</span>
      ),
    },
    {
      key: "latest_invoice",
      label: "Latest invoice",
      hideBelow: "md",
      sortValue: (supplier) => supplier.latest_invoice_date ?? null,
      sortType: "date",
      render: (supplier) => formatDate(supplier.latest_invoice_date),
    },
    {
      key: "payments",
      label: "Payments",
      render: () => <StatusPill label="None recorded" tone="neutral" />,
    },
  ];

  const busy = summaryLoading || (view === "invoices" ? invoicesLoading : suppliersLoading);

  return (
    <div className="space-y-4">
      <PageHeader
        title="Accounts Payable"
        subtitle="Recorded supplier invoices and supplier totals. This application holds no supplier payment record."
        actions={
          <>
            <Tooltip label="Reload these supplier invoices">
              <button type="button" className={buttonSecondary} onClick={reload} disabled={busy}>
                {busy ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
              </button>
            </Tooltip>
            {canExport && (
              <Tooltip label="Export the recorded supplier invoices as CSV">
                <a className={buttonPrimary} href={financeApi.payables.exportUrl({ search: search || undefined })}>
                  <Download className="h-4 w-4" /> Export CSV
                </a>
              </Tooltip>
            )}
          </>
        }
      />

      <PolicyBanner
        title="Recorded claims, not settled payables"
        lines={[
          "A supplier invoice is a record of a supplier claim (Phase 21 decision P7). It is not approved, paid or settled.",
          "No supplier payment record exists, so no paid amount and no outstanding payable balance is reported.",
          "Supplier payment and settlement need the owner's approval (decision D25-08) before they can be implemented.",
        ]}
      />

      {summaryError && <ErrorBanner message={summaryError} />}

      {summary && (
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
          {summary.currencies.length === 0 && <Figure label="Recorded" value="—" hint="No supplier invoices recorded" />}
          {summary.currencies.map((currency) => (
            <Figure
              key={currency.currency}
              label={`Recorded (${currency.currency})`}
              value={formatMoney(currency.recorded_total, currency.currency)}
              hint={`${currency.invoice_count} invoices · ${formatMoney(currency.due_passed_total, currency.currency)} past due date`}
            />
          ))}
          <Figure label="Suppliers" value={summary.suppliers} hint={`As at ${summary.as_of}`} />
        </div>
      )}

      <Tabs
        tabs={[
          { key: "invoices", label: "Supplier invoices" },
          { key: "suppliers", label: "Supplier totals" },
        ]}
        active={view}
        onChange={setView}
      />

      <Panel>
        {view === "invoices" ? (
          <DataTable
            columns={invoiceColumns}
            rows={visibleInvoices}
            rowKey={(invoice) => invoice.id}
            caption="Recorded supplier invoices"
            loading={invoicesLoading}
            error={invoicesError}
            emptyLabel="No supplier invoices match this search."
            toolbar={
              <div className="w-full">
                <input
                  className={inputClass}
                  placeholder="Search supplier, invoice number or reference"
                  value={search}
                  onChange={(event) => setSearch(event.target.value)}
                  aria-label="Search supplier invoices"
                />
              </div>
            }
          />
        ) : (
          <DataTable
            columns={supplierColumns}
            rows={visibleSuppliers}
            rowKey={(supplier) => `${supplier.supplier_id}-${supplier.currency}`}
            caption="Supplier invoice totals"
            loading={suppliersLoading}
            error={suppliersError}
            emptyLabel="No supplier totals match this search."
            toolbar={
              <div className="w-full">
                <input
                  className={inputClass}
                  placeholder="Search supplier, invoice number or reference"
                  value={search}
                  onChange={(event) => setSearch(event.target.value)}
                  aria-label="Search supplier totals"
                />
              </div>
            }
          />
        )}
      </Panel>

      <Panel>
        <p className="text-xs leading-relaxed text-[var(--color-text-secondary)]">
          Supplier totals are derived from recorded supplier invoices only — never from purchase orders. A purchase order is a commitment,
          not a payable.
        </p>
      </Panel>
    </div>
  );
}
