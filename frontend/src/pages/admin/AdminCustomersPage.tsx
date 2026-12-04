import { useCallback, useEffect, useState } from "react";
import { Plus, Search } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import CustomerDetailModal from "@/components/admin/customers/CustomerDetailModal";
import CustomerFormModal, { type EditableCustomer } from "@/components/admin/customers/CustomerFormModal";
import type { CustomerCapabilities } from "@/lib/customers";
import type { CustomerSummary } from "@/types/customers";
import { useFocusHighlight } from "@/hooks/useFocusHighlight";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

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
  const [search, setSearch] = useState("");
  const focusedCustomerId = useFocusHighlight("customer");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [formModal, setFormModal] = useState<{ mode: "create" | "edit"; customer?: EditableCustomer | null } | null>(null);

  const load = useCallback(async () => {
    const res = await api.get<{ data: { data: CustomerSummary[] } }>("/admin/customers", {
      params: search.trim() ? { search: search.trim() } : {},
    });
    setCustomers(res.data.data?.data || []);
  }, [search]);

  useEffect(() => {
    void load();
  }, [load]);

  // A notification's contextual action opens the exact customer profile.
  useEffect(() => {
    if (focusedCustomerId) setSelectedId(focusedCustomerId);
  }, [focusedCustomerId]);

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

      <Panel>
        <div className="relative max-w-sm">
          <Search className="pointer-events-none absolute left-3.5 top-3 h-4 w-4 text-[var(--color-text-secondary)]" />
          <input
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search by name, email, or phone..."
            className={`${inputClass} pl-10`}
          />
        </div>
      </Panel>

      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Reference</Th>
                <Th>Name</Th>
                <Th>Contact</Th>
                <Th>Status</Th>
                <Th>Action</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {customers.map((c) => (
                <tr key={c.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td className="font-mono text-xs">{c.reference}</Td>
                  <Td className="font-semibold">{c.name}</Td>
                  <Td>
                    <p>{c.phone}</p>
                    <p className="text-xs text-[var(--color-text-secondary)]">{c.email || "No email"}</p>
                  </Td>
                  <Td>
                    <StatusPill label={c.status} tone={c.status === "active" ? "success" : "neutral"} />
                  </Td>
                  <Td>
                    <button type="button" onClick={() => setSelectedId(c.id)} className={buttonSecondary}>
                      Inspect
                    </button>
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-2.5 md:hidden">
          {customers.map((c) => (
            <div key={c.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5 space-y-2.5">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="font-mono text-[11px] font-bold text-[var(--color-text-secondary)]">{c.reference}</p>
                  <p className="mt-0.5 font-display text-sm font-bold text-[var(--color-text)]">{c.name}</p>
                  <p className="text-xs text-[var(--color-text-secondary)]">{c.phone} · {c.email || "No email"}</p>
                </div>
                <StatusPill label={c.status} tone={c.status === "active" ? "success" : "neutral"} />
              </div>
              <div className="flex justify-end border-t border-[var(--color-border)] pt-2">
                <button type="button" onClick={() => setSelectedId(c.id)} className={`${buttonSecondary} !min-h-[38px] !px-3 !text-xs`}>
                  Inspect
                </button>
              </div>
            </div>
          ))}
        </div>
      </Panel>

      {selectedId !== null && (
        <CustomerDetailModal
          customerId={selectedId}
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
