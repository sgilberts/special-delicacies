import { useCallback, useEffect, useState } from "react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { useProfileRealtime } from "@/hooks/useProfileRealtime";
import CrmCustomerPanel from "@/components/admin/crm/CrmCustomerPanel";
import SegmentStrip from "@/components/admin/crm/SegmentStrip";
import type { CrmCategory, CrmCustomerRow, CrmSegment } from "@/types/crm";
import { PageHeader, Panel, TableShell, Td, Th, buttonSecondary } from "@/components/inventory/InventoryUi";

export default function AdminCrmPage() {
  const { user } = useAuth();
  const perms = user?.permissions ?? [];
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;

  const [categories, setCategories] = useState<CrmCategory[]>([]);
  const [segments, setSegments] = useState<CrmSegment[]>([]);
  const [customers, setCustomers] = useState<CrmCustomerRow[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);

  const load = useCallback(async () => {
    const [catRes, segRes, custRes] = await Promise.all([
      api.get<{ data: CrmCategory[] }>("/admin/crm/categories"),
      api.get<{ data: CrmSegment[] }>("/admin/crm/segments"),
      api.get<{ data: CrmCustomerRow[] }>("/admin/crm/customers"),
    ]);
    setCategories(catRes.data.data || []);
    setSegments(segRes.data.data || []);
    setCustomers(custRes.data.data || []);
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  useProfileRealtime("customers", () => { void load(); });

  return (
    <div className="space-y-6">
      <PageHeader title="CRM & Segments" subtitle="Guest segments, loyalty activity, relationship notes, and interaction timelines." />
      <SegmentStrip segments={segments} />

      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Customer</Th>
                <Th>Contact</Th>
                <Th>Tags</Th>
                <Th>Points</Th>
                <Th>Action</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {customers.map((c) => (
                <tr key={c.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td>
                    <p className="font-semibold">{c.name}</p>
                    <p className="font-mono text-xs text-[var(--color-text-secondary)]">{c.reference}</p>
                  </Td>
                  <Td>
                    <p>{c.phone}</p>
                    <p className="text-xs text-[var(--color-text-secondary)]">{c.email || "—"}</p>
                  </Td>
                  <Td className="text-xs">{c.categories.map((slug) => categories.find((cat) => cat.slug === slug)?.name ?? slug).join(", ") || "Standard"}</Td>
                  <Td className="tabular-nums font-bold text-[var(--color-accent)]">{c.points_balance ?? "—"}</Td>
                  <Td>
                    <button type="button" onClick={() => setSelectedId(c.id)} className={buttonSecondary}>
                      Open Profile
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
                  <p className="font-display text-sm font-bold text-[var(--color-text)]">{c.name}</p>
                  <p className="font-mono text-[11px] text-[var(--color-text-secondary)]">{c.reference} · {c.phone}</p>
                </div>
                <span className="rounded-full bg-[var(--accent-bg)] px-2.5 py-0.5 text-xs font-bold tabular-nums text-[var(--color-accent)]">
                  {c.points_balance ?? "—"} pts
                </span>
              </div>
              <div className="flex items-center justify-between border-t border-[var(--color-border)] pt-2">
                <span className="text-xs text-[var(--color-text-secondary)]">{c.categories.map((slug) => categories.find((cat) => cat.slug === slug)?.name ?? slug).join(", ") || "Standard"}</span>
                <button type="button" onClick={() => setSelectedId(c.id)} className={`${buttonSecondary} !min-h-[38px] !px-3 !text-xs`}>
                  Open Profile
                </button>
              </div>
            </div>
          ))}
        </div>
      </Panel>

      {selectedId !== null && (
        <CrmCustomerPanel
          customerId={selectedId}
          categories={categories}
          canManageCategories={isSuperAdmin || perms.includes("crm.manage_categories")}
          canManageNotes={isSuperAdmin || perms.includes("crm.manage_notes")}
          canViewHistory={isSuperAdmin || perms.includes("crm.view")}
          onClose={() => setSelectedId(null)}
          onChanged={() => void load()}
        />
      )}
    </div>
  );
}
