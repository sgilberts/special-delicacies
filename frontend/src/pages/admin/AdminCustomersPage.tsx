import { useCallback, useEffect, useState } from "react";
import { Plus, Search } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import CustomerDetailModal from "@/components/admin/customers/CustomerDetailModal";
import CustomerFormModal, { type EditableCustomer } from "@/components/admin/customers/CustomerFormModal";
import type { CustomerCapabilities } from "@/lib/customers";
import type { CustomerListMeta, CustomerSummary } from "@/types/customers";
import { useProfileRealtime } from "@/hooks/useProfileRealtime";
import { useFocusHighlight } from "@/hooks/useFocusHighlight";
import { EmptyState, ErrorBanner, LoadingState, PageHeader, Panel, StatusPill, TableShell, Td, Th, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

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
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [refresh, setRefresh] = useState(0);
  const [search, setSearch] = useState("");
  const focusedCustomerId = useFocusHighlight("customer");
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [formModal, setFormModal] = useState<{ mode: "create" | "edit"; customer?: EditableCustomer | null } | null>(null);

  const load = useCallback(async () => {
    try {
      const res = await api.get<{ data: CustomerSummary[]; meta: CustomerListMeta }>("/admin/customers", {
        params: { ...(search.trim() ? { search: search.trim() } : {}), ...(page > 1 ? { page } : {}) },
      });
      setCustomers(res.data.data ?? []);
      setMeta(res.data.meta ?? null);
      setError("");
    } catch {
      setError("Customers could not be loaded. Check your connection and try again.");
    } finally {
      setLoading(false);
    }
  }, [search, page]);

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
            onChange={(e) => { setSearch(e.target.value); setPage(1); }}
            placeholder="Search by name, email, or phone..."
            className={`${inputClass} pl-10`}
          />
        </div>
      </Panel>

      {error && <ErrorBanner message={error} />}

      <Panel>
        {loading ? <LoadingState label="Loading customers…" /> : customers.length === 0 && !error && <EmptyState message="No customers match this search." />}
        <div className={customers.length ? "hidden md:block" : "hidden"}>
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
        {meta && meta.last_page > 1 && (
          <div className="mt-4 flex items-center justify-between gap-3 text-xs">
            <span className="text-[var(--color-text-secondary)]">Page {meta.current_page} of {meta.last_page} · {meta.total} customers</span>
            <div className="flex gap-2">
              <button type="button" className={buttonSecondary} disabled={meta.current_page <= 1} onClick={() => setPage(meta.current_page - 1)}>Previous</button>
              <button type="button" className={buttonSecondary} disabled={meta.current_page >= meta.last_page} onClick={() => setPage(meta.current_page + 1)}>Next</button>
            </div>
          </div>
        )}
      </Panel>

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
