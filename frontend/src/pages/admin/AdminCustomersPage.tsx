import { useCallback, useEffect, useState } from "react";
import { Plus, Search } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import CustomerDetailModal from "@/components/admin/customers/CustomerDetailModal";
import CustomerFormModal, { type EditableCustomer } from "@/components/admin/customers/CustomerFormModal";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import type { CustomerCapabilities } from "@/lib/customers";
import type { CustomerListMeta, CustomerSummary } from "@/types/customers";
import { useProfileRealtime } from "@/hooks/useProfileRealtime";
import { useFocusHighlight } from "@/hooks/useFocusHighlight";
import { DEFAULT_PAGE_SIZE, serverSortParams, type PageSizeOption, type SortState } from "@/lib/tableModel";
import { PageHeader, StatusPill, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminCustomersPage() {
  const { user } = useAuth();
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  const perms = user?.permissions ?? [];

  const capabilities: CustomerCapabilities = {
    canView: isSuperAdmin || perms.includes("customers.view"),
    canCreate: isSuperAdmin || perms.includes("customers.create"),
    canUpdate: isSuperAdmin || perms.includes("customers.update"),
    canArchive: isSuperAdmin || perms.includes("customers.archive"),
    canRestore: isSuperAdmin || perms.includes("customers.restore"),
    canViewFinancials: isSuperAdmin || perms.includes("customers.view_financials"),
  };

  const [customers, setCustomers] = useState<CustomerSummary[]>([]);
  const [meta, setMeta] = useState<CustomerListMeta | null>(null);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  // The customer API accepts these two sort keys only, so only these two
  // headers offer a sort the backend actually performs.
  const [sort, setSort] = useState<SortState>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [refresh, setRefresh] = useState(0);
  const [search, setSearch] = useState("");
  const focusedCustomerId = useFocusHighlight("customer");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [formModal, setFormModal] = useState<{ mode: "create" | "edit"; customer?: EditableCustomer | null } | null>(null);

  const load = useCallback(async () => {
    try {
      // Every filter the page had is kept; the API validates `sort`,
      // `direction` and `per_page` again on its side.
      const params: Record<string, string | number> = { per_page: pageSize };
      if (search.trim()) params.search = search.trim();
      if (page > 1) params.page = page;
      for (const [key, value] of Object.entries(serverSortParams(sort))) params[key] = value;

      const res = await api.get<{ data: CustomerSummary[]; meta: CustomerListMeta }>("/admin/customers", { params });
      setCustomers(res.data.data ?? []);
      setMeta(res.data.meta ?? null);
      setError("");
    } catch {
      setError("Customers could not be loaded. Check your connection and try again.");
    } finally {
      setLoading(false);
    }
  }, [search, page, pageSize, sort]);

  useEffect(() => {
    void load();
  }, [load]);

  // A customer (or another staff member) saved a profile: re-read the list and
  // the open record.
  useProfileRealtime("customers", () => {
    void load();
    setRefresh((count) => count + 1);
  });

  // A notification's contextual action opens the exact customer profile.
  useEffect(() => {
    if (focusedCustomerId) setSelectedId(focusedCustomerId);
  }, [focusedCustomerId]);

  const columns: DataTableColumn<CustomerSummary>[] = [
    {
      key: "reference",
      label: "Reference",
      render: (customer) => <span className="font-mono text-xs text-[var(--color-text-secondary)]">{customer.reference}</span>,
    },
    {
      key: "name",
      label: "Name",
      cardTitle: true,
      sortValue: (customer) => customer.name,
      sortType: "text",
      render: (customer) => <span className="font-semibold">{customer.name}</span>,
    },
    {
      key: "contact",
      label: "Contact",
      render: (customer) => (
        <>
          <p>{customer.phone}</p>
          <p className="text-xs text-[var(--color-text-secondary)]">{customer.email || "No email"}</p>
        </>
      ),
    },
    {
      key: "joined",
      label: "Joined",
      hideBelow: "md",
      sortValue: (customer) => customer.joined_at ?? null,
      sortType: "date",
      render: (customer) => (
        <span className="whitespace-nowrap text-xs text-[var(--color-text-secondary)]">
          {customer.joined_at ? new Date(customer.joined_at).toLocaleDateString() : "—"}
        </span>
      ),
    },
    {
      key: "status",
      label: "Status",
      render: (customer) => <StatusPill label={customer.status} tone={customer.status === "active" ? "success" : "neutral"} />,
    },
    {
      key: "actions",
      label: "Action",
      align: "right",
      cardActions: true,
      render: (customer) => (
        <Tooltip label="View this customer's profile and activity">
          <button type="button" onClick={() => setSelectedId(customer.id)} className={buttonSecondary}>
            Inspect
          </button>
        </Tooltip>
      ),
    },
  ];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Customers"
        subtitle="Manage registered dining, delivery, catering, and corporate contacts."
        actions={
          capabilities.canCreate && (
            <button type="button" onClick={() => setFormModal({ mode: "create" })} className={buttonPrimary}>
              <Plus className="h-4 w-4" /> New Customer
            </button>
          )
        }
      />

      <DataTable
        columns={columns}
        rows={customers}
        rowKey={(customer) => customer.id}
        caption="Registered customers"
        loading={loading}
        error={error}
        emptyLabel="No customers match this search."
        toolbar={
          <div className="relative w-full max-w-sm">
            <Search
              className="pointer-events-none absolute left-3.5 top-3 h-4 w-4 text-[var(--color-text-secondary)]"
              aria-hidden="true"
            />
            <input
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPage(1); }}
              placeholder="Search by name, email, or phone..."
              aria-label="Search customers by name, email or phone"
              className={`${inputClass} pl-10`}
            />
          </div>
        }
        server={{
          page,
          pageCount: Math.max(1, meta?.last_page ?? 1),
          total: meta?.total ?? customers.length,
          pageSize,
          sort,
          onPage: setPage,
          onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
          onSort: (next) => { setSort(next); setPage(1); },
          busy: loading,
        }}
      />

      {selectedId !== null && (
        <CustomerDetailModal
          customerId={selectedId}
          refreshSignal={refresh}
          capabilities={capabilities}
          onClose={() => setSelectedId(null)}
          onEdit={(cust) => {
            setSelectedId(null);
            setFormModal({ mode: "edit", customer: cust });
          }}
          onArchive={() => setSelectedId(null)}
          onRestore={() => setSelectedId(null)}
        />
      )}

      {formModal && (
        <CustomerFormModal
          mode={formModal.mode}
          customer={formModal.customer}
          onClose={() => setFormModal(null)}
          onSaved={() => {
            setFormModal(null);
            void load();
          }}
        />
      )}
    </div>
  );
}
