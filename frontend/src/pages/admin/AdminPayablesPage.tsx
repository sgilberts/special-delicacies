import { useCallback, useEffect, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { DEFAULT_PAGE_SIZE, type PageSizeOption } from "@/lib/tableModel";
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
import { financeApi, type FinanceMeta, type PayablesSummary, type SupplierInvoiceRow, type SupplierTotalRow } from "@/lib/finance";

type View = "invoices" | "suppliers";

export default function AdminPayablesPage() {
  const { user } = useAuth();
  const permissions = user?.permissions ?? [];
  const canExport = hasAnyPermission(permissions, ["financials.reports.export"], user?.roles);

  const [summary, setSummary] = useState<PayablesSummary | null>(null);
  const [view, setView] = useState<View>("invoices");
  const [invoices, setInvoices] = useState<SupplierInvoiceRow[]>([]);
  const [suppliers, setSuppliers] = useState<SupplierTotalRow[]>([]);
  const [meta, setMeta] = useState<FinanceMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [search, setSearch] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const [summaryResponse, listResponse] = await Promise.all([
        financeApi.payables.summary({}),
        view === "invoices"
          ? financeApi.payables.list({ page, per_page: pageSize, search: search || undefined })
          : financeApi.payables.suppliers({ page, per_page: pageSize, search: search || undefined }),
      ]);
      setSummary(summaryResponse.data.data ?? null);
      if (view === "invoices") {
        setInvoices(listResponse.data.data ?? []);
      } else {
        setSuppliers(listResponse.data.data ?? []);
      }
      setMeta(listResponse.data.meta ?? null);
    } catch (caught) {
      setError(apiMessage(caught, "Supplier invoices could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [view, page, pageSize, search]);

  useEffect(() => {
    void load();
  }, [load]);

  const handlePageSizeChange = (size: PageSizeOption) => {
    setPageSize(size);
    setPage(1);
  };

  // Both registers are paginated by the API, which takes no sort parameter, so
  // the shared table keeps the server pager and offers no sortable headers.
  const invoiceColumns: DataTableColumn<SupplierInvoiceRow>[] = [
    {
      key: "reference",
      label: "Reference",
      cardTitle: true,
      render: (invoice) => <span className="font-mono text-xs">{invoice.reference}</span>,
    },
    {
      key: "supplier",
      label: "Supplier",
      render: (invoice) => invoice.supplier,
    },
    {
      key: "invoice_number",
      label: "Supplier invoice",
      hideBelow: "md",
      render: (invoice) => invoice.invoice_number,
    },
    {
      key: "invoice_date",
      label: "Invoice date",
      hideBelow: "md",
      render: (invoice) => formatDate(invoice.invoice_date),
    },
    {
      key: "due_date",
      label: "Due",
      hideBelow: "lg",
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
      render: (invoice) => (
        <span className="font-semibold tabular-nums">{formatMoney(invoice.amount, invoice.currency)}</span>
      ),
    },
    {
      key: "procurement",
      label: "Procurement",
      hideBelow: "xl",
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

  const supplierColumns: DataTableColumn<SupplierTotalRow>[] = [
    {
      key: "supplier",
      label: "Supplier",
      cardTitle: true,
      render: (supplier) => supplier.supplier,
    },
    {
      key: "currency",
      label: "Currency",
      render: (supplier) => supplier.currency,
    },
    {
      key: "invoices",
      label: "Invoices",
      align: "right",
      render: (supplier) => <span className="tabular-nums">{supplier.invoice_count}</span>,
    },
    {
      key: "recorded_total",
      label: "Recorded total",
      align: "right",
      render: (supplier) => (
        <span className="font-semibold tabular-nums">{formatMoney(supplier.recorded_total, supplier.currency)}</span>
      ),
    },
    {
      key: "due_passed_total",
      label: "Past due date",
      align: "right",
      render: (supplier) => (
        <span className="tabular-nums">{formatMoney(supplier.due_passed_total, supplier.currency)}</span>
      ),
    },
    {
      key: "latest_invoice",
      label: "Latest invoice",
      hideBelow: "md",
      render: (supplier) => formatDate(supplier.latest_invoice_date),
    },
    {
      key: "payments",
      label: "Payments",
      render: () => <StatusPill label="None recorded" tone="neutral" />,
    },
  ];

  return (
    <div className="space-y-4">
      <PageHeader
        title="Accounts Payable"
        subtitle="Recorded supplier invoices and supplier totals. This application holds no supplier payment record."
        actions={
          <>
            <Tooltip label="Reload these supplier invoices">
              <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
                {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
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

      {error && <ErrorBanner message={error} />}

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
        onChange={(next) => {
          setView(next);
          setPage(1);
        }}
      />

      <Panel>
        {view === "invoices" ? (
          <DataTable
            columns={invoiceColumns}
            rows={invoices}
            rowKey={(invoice) => invoice.id}
            caption="Recorded supplier invoices"
            loading={loading}
            emptyLabel="No supplier invoices recorded."
            toolbar={
              <div className="w-full">
                <input
                  className={inputClass}
                  placeholder="Search supplier, invoice number or reference"
                  value={search}
                  onChange={(event) => {
                    setSearch(event.target.value);
                    setPage(1);
                  }}
                  aria-label="Search supplier invoices"
                />
              </div>
            }
            server={{
              page,
              pageCount: meta?.last_page ?? 1,
              total: meta?.total ?? 0,
              pageSize,
              sort: null,
              onPage: setPage,
              onPageSizeChange: handlePageSizeChange,
              onSort: () => undefined,
              busy: loading,
            }}
          />
        ) : (
          <DataTable
            columns={supplierColumns}
            rows={suppliers}
            rowKey={(supplier) => `${supplier.supplier_id}-${supplier.currency}`}
            caption="Supplier invoice totals"
            loading={loading}
            emptyLabel="No supplier totals to show."
            toolbar={
              <div className="w-full">
                <input
                  className={inputClass}
                  placeholder="Search supplier, invoice number or reference"
                  value={search}
                  onChange={(event) => {
                    setSearch(event.target.value);
                    setPage(1);
                  }}
                  aria-label="Search supplier totals"
                />
              </div>
            }
            server={{
              page,
              pageCount: meta?.last_page ?? 1,
              total: meta?.total ?? 0,
              pageSize,
              sort: null,
              onPage: setPage,
              onPageSizeChange: handlePageSizeChange,
              onSort: () => undefined,
              busy: loading,
            }}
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
