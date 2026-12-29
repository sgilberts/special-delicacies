import { useCallback, useEffect, useState } from "react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { useProfileRealtime } from "@/hooks/useProfileRealtime";
import CrmCustomerPanel from "@/components/admin/crm/CrmCustomerPanel";
import SegmentStrip from "@/components/admin/crm/SegmentStrip";
import type { CrmCategory, CrmCustomerRow, CrmSegment } from "@/types/crm";
import { PageHeader, Panel, buttonSecondary } from "@/components/inventory/InventoryUi";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";

export default function AdminCrmPage() {
  const { user } = useAuth();
  const perms = user?.permissions ?? [];
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;

  const [categories, setCategories] = useState<CrmCategory[]>([]);
  const [segments, setSegments] = useState<CrmSegment[]>([]);
  const [customers, setCustomers] = useState<CrmCustomerRow[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const [catRes, segRes, custRes] = await Promise.all([
        api.get<{ data: CrmCategory[] }>("/admin/crm/categories"),
        api.get<{ data: CrmSegment[] }>("/admin/crm/segments"),
        api.get<{ data: CrmCustomerRow[] }>("/admin/crm/customers"),
      ]);
      setCategories(catRes.data.data || []);
      setSegments(segRes.data.data || []);
      setCustomers(custRes.data.data || []);
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  useProfileRealtime("customers", () => { void load(); });

  const categoryLabel = (customer: CrmCustomerRow) =>
    customer.categories.map((slug) => categories.find((cat) => cat.slug === slug)?.name ?? slug).join(", ") || "Standard";

  // The whole customer list arrives in one request, so the shared table sorts
  // and pages the loaded rows locally.
  const columns: DataTableColumn<CrmCustomerRow>[] = [
    {
      key: "customer",
      label: "Customer",
      cardTitle: true,
      sortValue: (customer) => customer.name,
      sortType: "text",
      render: (customer) => (
        <>
          <p className="font-semibold">{customer.name}</p>
          <p className="font-mono text-xs text-[var(--color-text-secondary)]">{customer.reference}</p>
        </>
      ),
    },
    {
      key: "contact",
      label: "Contact",
      sortValue: (customer) => customer.phone,
      sortType: "text",
      render: (customer) => (
        <>
          <p>{customer.phone}</p>
          <p className="text-xs text-[var(--color-text-secondary)]">{customer.email || "—"}</p>
        </>
      ),
    },
    {
      key: "tags",
      label: "Tags",
      sortValue: categoryLabel,
      sortType: "text",
      render: (customer) => <span className="text-xs">{categoryLabel(customer)}</span>,
    },
    {
      key: "points",
      label: "Points",
      align: "right",
      sortValue: (customer) => customer.points_balance,
      sortType: "number",
      render: (customer) => (
        <span className="tabular-nums font-bold text-[var(--color-accent)]">{customer.points_balance ?? "—"}</span>
      ),
    },
    {
      key: "actions",
      label: "Action",
      align: "right",
      cardActions: true,
      render: (customer) => (
        <Tooltip label={`Open the CRM profile for ${customer.name}`}>
          <button
            type="button"
            onClick={() => setSelectedId(customer.id)}
            className={buttonSecondary}
            aria-label={`Open the CRM profile for ${customer.name}`}
          >
            Open Profile
          </button>
        </Tooltip>
      ),
    },
  ];

  return (
    <div className="space-y-6">
      <PageHeader title="CRM & Segments" subtitle="Guest segments, loyalty activity, relationship notes, and interaction timelines." />
      <SegmentStrip segments={segments} />

      <Panel>
        <DataTable
          columns={columns}
          rows={customers}
          rowKey={(customer) => customer.id}
          caption="CRM customers"
          loading={loading}
          emptyLabel="No customers yet."
          defaultPageSize={DEFAULT_PAGE_SIZE}
        />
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
