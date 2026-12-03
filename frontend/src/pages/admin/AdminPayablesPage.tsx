import { useCallback, useEffect, useState } from "react";
import { Download, Loader2, RefreshCw } from "lucide-react";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import {
  EmptyState,
  ErrorBanner,
  Figure,
  LoadingState,
  PageHeader,
  Pager,
  Panel,
  PolicyBanner,
  StatusPill,
  TableShell,
  Tabs,
  Td,
  Th,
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
          ? financeApi.payables.list({ page, per_page: 20, search: search || undefined })
          : financeApi.payables.suppliers({ page, per_page: 20, search: search || undefined }),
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
  }, [view, page, search]);

  useEffect(() => {
    void load();
  }, [load]);

  return (
    <div className="space-y-4">
      <PageHeader
        title="Accounts Payable"
        subtitle="Recorded supplier invoices and supplier totals. This application holds no supplier payment record."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void load()} disabled={loading}>
              {loading ? <Loader2 className="h-4 w-4 animate-spin" /> : <RefreshCw className="h-4 w-4" />} Refresh
            </button>
            {canExport && (
              <a className={buttonPrimary} href={financeApi.payables.exportUrl({ search: search || undefined })}>
                <Download className="h-4 w-4" /> Export CSV
              </a>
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
        <div className="mb-3">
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

        {loading && (view === "invoices" ? invoices : suppliers).length === 0 ? (
          <LoadingState label="Loading supplier invoices…" />
        ) : view === "invoices" ? (
          invoices.length === 0 ? (
            <EmptyState message="No supplier invoices recorded." />
          ) : (
            <TableShell>
              <thead>
                <tr>
                  <Th>Reference</Th>
                  <Th>Supplier</Th>
                  <Th className="hidden md:table-cell">Supplier invoice</Th>
                  <Th className="hidden md:table-cell">Invoice date</Th>
                  <Th className="hidden lg:table-cell">Due</Th>
                  <Th className="text-right">Recorded amount</Th>
                  <Th className="hidden xl:table-cell">Procurement</Th>
                  <Th>Settlement</Th>
                </tr>
              </thead>
              <tbody>
                {invoices.map((invoice) => (
                  <tr key={invoice.id}>
                    <Td><span className="font-mono text-xs">{invoice.reference}</span></Td>
                    <Td>{invoice.supplier}</Td>
                    <Td className="hidden md:table-cell">{invoice.invoice_number}</Td>
                    <Td className="hidden md:table-cell">{formatDate(invoice.invoice_date)}</Td>
                    <Td className="hidden lg:table-cell">
                      {formatDate(invoice.due_date)}
                      {invoice.due_passed && <span className="ml-1 text-xs text-[var(--color-danger)]">past due</span>}
                    </Td>
                    <Td className="text-right font-semibold">{formatMoney(invoice.amount, invoice.currency)}</Td>
                    <Td className="hidden xl:table-cell">
                      {invoice.purchase_order_reference ?? "—"}
                      {invoice.goods_receipt_reference ? ` · ${invoice.goods_receipt_reference}` : ""}
                    </Td>
                    <Td><StatusPill label="Not recorded" tone="neutral" /></Td>
                  </tr>
                ))}
              </tbody>
            </TableShell>
          )
        ) : suppliers.length === 0 ? (
          <EmptyState message="No supplier totals to show." />
        ) : (
          <TableShell>
            <thead>
              <tr>
                <Th>Supplier</Th>
                <Th>Currency</Th>
                <Th className="text-right">Invoices</Th>
                <Th className="text-right">Recorded total</Th>
                <Th className="text-right">Past due date</Th>
                <Th className="hidden md:table-cell">Latest invoice</Th>
                <Th>Payments</Th>
              </tr>
            </thead>
            <tbody>
              {suppliers.map((supplier) => (
                <tr key={`${supplier.supplier_id}-${supplier.currency}`}>
                  <Td>{supplier.supplier}</Td>
                  <Td>{supplier.currency}</Td>
                  <Td className="text-right">{supplier.invoice_count}</Td>
                  <Td className="text-right font-semibold">{formatMoney(supplier.recorded_total, supplier.currency)}</Td>
                  <Td className="text-right">{formatMoney(supplier.due_passed_total, supplier.currency)}</Td>
                  <Td className="hidden md:table-cell">{formatDate(supplier.latest_invoice_date)}</Td>
                  <Td><StatusPill label="None recorded" tone="neutral" /></Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        )}

        <Pager meta={meta} onPage={setPage} />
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
