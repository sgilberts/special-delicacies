import { useCallback, useEffect, useState } from "react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { useProfileRealtime } from "@/hooks/useProfileRealtime";
import { useCollection } from "@/hooks/useCollection";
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
  const [definitionsLoading, setDefinitionsLoading] = useState(true);
  const [definitionsError, setDefinitionsError] = useState("");

  // Every customer is read once into the browser cache; the shared table pages
  // and sorts them locally from there.
  const { rows: customers, loading, error, refresh } = useCollection<CrmCustomerRow>("/admin/crm/customers");

  const loadDefinitions = useCallback(async () => {
    setDefinitionsLoading(true);
    try {
      const [catRes, segRes] = await Promise.all([
        api.get<{ data: CrmCategory[] }>("/admin/crm/categories"),
        api.get<{ data: { segments: CrmSegment[]; generated_at: string } }>("/admin/crm/segments"),
      ]);
      setCategories(catRes.data.data || []);
      // The segments endpoint answers with { segments, generated_at }.
      const segmentList = segRes.data.data?.segments;
      setSegments(Array.isArray(segmentList) ? segmentList : []);
      setDefinitionsError("");
    } catch {
      setDefinitionsError("Segments could not be loaded.");
    } finally {
      setDefinitionsLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadDefinitions();
  }, [loadDefinitions]);

  // A profile saved elsewhere re-reads the cached set in the background, so the
  // table updates in place without a reload or a loading flash.
  useProfileRealtime("customers", () => {
    void refresh();
    void loadDefinitions();
  });

  const categoryLabel = (customer: CrmCustomerRow) =>
    customer.categories.map((slug) => categories.find((cat) => cat.slug === slug)?.name ?? slug).join(", ") || "Standard";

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

  const [selectedId, setSelectedId] = useState<number | null>(null);

  return (
    <div className="space-y-6">
      <PageHeader title="CRM & Segments" subtitle="Guest segments, loyalty activity, relationship notes, and interaction timelines." />
      {definitionsError ? (
        <p role="alert" className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 text-sm text-[var(--color-danger)]">
          {definitionsError}
        </p>
      ) : definitionsLoading && segments.length === 0 ? (
        <p className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 text-sm text-[var(--color-text-secondary)]">
          Loading segments…
        </p>
      ) : (
        <SegmentStrip segments={segments} />
      )}

      <Panel>
        <DataTable
          columns={columns}
          rows={customers}
          rowKey={(customer) => customer.id}
          caption="CRM customers"
          loading={loading}
          error={error}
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
          onChanged={() => void refresh()}
        />
      )}
    </div>
  );
}
