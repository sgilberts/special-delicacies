import { useEffect, useMemo, useState } from "react";
import { Plus, Search } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import CustomerDetailModal from "@/components/admin/customers/CustomerDetailModal";
import CustomerFormModal, { type EditableCustomer } from "@/components/admin/customers/CustomerFormModal";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import type { CustomerCapabilities } from "@/lib/customers";
import type { CustomerSummary } from "@/types/customers";
import { useProfileRealtime } from "@/hooks/useProfileRealtime";
import { useFocusHighlight } from "@/hooks/useFocusHighlight";
import { useCollection } from "@/hooks/useCollection";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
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

  // The whole customer list is read once into the browser cache; paging,
  // sorting and searching then happen in the browser, so the table never
  // reloads and never re-reads the database.
  const { rows: customers, loading, error, merge, refresh: refreshCollection } = useCollection<CustomerSummary>("/admin/customers");
  const [search, setSearch] = useState("");
  const [detailRefresh, setDetailRefresh] = useState(0);
  const focusedCustomerId = useFocusHighlight("customer");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [formModal, setFormModal] = useState<{ mode: "create" | "edit"; customer?: EditableCustomer | null } | null>(null);

  const visibleCustomers = useMemo(() => {
    const term = search.trim().toLowerCase();
    if (!term) return customers;
    return customers.filter((customer) =>
      [customer.name, customer.email, customer.phone, customer.reference]
        .some((value) => (value ?? "").toLowerCase().includes(term)),
    );
  }, [customers, search]);

  // A saved profile updates that single row in place; the table keeps its
  // page, sort and scroll position and the open record re-reads itself.
  useProfileRealtime("customers", (id) => {
    setDetailRefresh((count) => count + 1);
    if (id === null) return;
    void api
      .get<{ data: { customer: CustomerSummary } }>(`/admin/customers/${id}`)
      .then((response) => {
        const profile = response.data.data?.customer;
        if (!profile) return;
        merge(id, {
          name: profile.name,
          email: profile.email,
          phone: profile.phone,
          status: profile.status,
          joined_at: profile.joined_at,
        });
      })
      .catch(() => undefined);
  });

  // A notification's contextual action opens the exact customer profile.
  useEffect(() => {
    if (focusedCustomerId) setSelectedId(focusedCustomerId);
  }, [focusedCustomerId]);

  const columns: DataTableColumn<CustomerSummary>[] = [
    {
      key: "reference",
      label: "Reference",
      sortValue: (customer) => customer.reference,
      sortType: "reference",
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
      sortValue: (customer) => customer.phone,
      sortType: "text",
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
      sortValue: (customer) => customer.status,
      sortType: "status",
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
        rows={visibleCustomers}
        rowKey={(customer) => customer.id}
        caption="Registered customers"
        loading={loading}
        error={error}
        emptyLabel="No customers match this search."
        defaultPageSize={DEFAULT_PAGE_SIZE}
        toolbar={
          <div className="relative w-full max-w-sm">
            <Search
              className="pointer-events-none absolute left-3.5 top-3 h-4 w-4 text-[var(--color-text-secondary)]"
              aria-hidden="true"
            />
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search by name, email, or phone..."
              aria-label="Search customers by name, email or phone"
              className={`${inputClass} pl-10`}
            />
          </div>
        }
      />

      {selectedId !== null && (
        <CustomerDetailModal
          customerId={selectedId}
          refreshSignal={detailRefresh}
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
            void refreshCollection();
          }}
        />
      )}
    </div>
  );
}
