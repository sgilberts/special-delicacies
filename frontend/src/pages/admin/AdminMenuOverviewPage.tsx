import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import type { MenuCategory, MenuItem } from "@/types/api";
import { formatCedis } from "@/lib/hospitality";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";
import { PageHeader, Panel, StatCard, StatusPill } from "@/components/inventory/InventoryUi";

type MenuOverviewData = {
  categories_count: number;
  items_count: number;
  available_count: number;
  categories: MenuCategory[];
  items: MenuItem[];
};

export default function AdminMenuOverviewPage() {
  const [data, setData] = useState<MenuOverviewData | null>(null);

  useEffect(() => {
    api.get<{ data: MenuOverviewData }>("/admin/menu/overview").then((res) => setData(res.data.data));
  }, []);

  // The overview arrives in one payload, so the shared table sorts and pages it.
  const columns: DataTableColumn<MenuItem>[] = [
    {
      key: "dish",
      label: "Dish",
      cardTitle: true,
      sortValue: (item) => item.name,
      sortType: "text",
      render: (item) => <span className="font-semibold text-[var(--color-text)]">{item.name}</span>,
    },
    {
      key: "price",
      label: "Price",
      align: "right",
      sortValue: (item) => item.price,
      sortType: "currency",
      render: (item) => <span className="tabular-nums font-bold">{formatCedis(item.price)}</span>,
    },
    {
      key: "status",
      label: "Status",
      sortValue: (item) => (item.is_available ? "Available" : "86'd"),
      sortType: "status",
      render: (item) => <StatusPill label={item.is_available ? "Available" : "86'd"} tone={item.is_available ? "success" : "danger"} />,
    },
  ];

  return (
    <div className="space-y-6">
      <PageHeader
        title="Menu Overview"
        subtitle="Catalogue readiness across categories and published dishes."
        actions={
          <>
            <Link to="/admin/categories" className="btn-ghost rounded-xl border px-4 py-2 text-sm font-semibold no-underline">
              Manage Categories
            </Link>
            <Link to="/admin/items" className="btn-accent rounded-xl px-4 py-2 text-sm font-bold no-underline">
              Manage Menu Items
            </Link>
          </>
        }
      />

      <div className="grid gap-3.5 sm:grid-cols-3">
        <StatCard label="Categories" value={data?.categories_count ?? 0} tone="info" />
        <StatCard label="Total Dishes" value={data?.items_count ?? 0} tone="neutral" />
        <StatCard label="Available Now" value={data?.available_count ?? 0} tone="success" />
      </div>

      <Panel>
        <h2 className="font-display mb-3 text-base font-bold text-[var(--color-text)]">Menu Items Snapshot</h2>
        <DataTable
          columns={columns}
          rows={data?.items ?? []}
          rowKey={(item) => item.id}
          caption="Menu items snapshot"
          defaultPageSize={DEFAULT_PAGE_SIZE}
          emptyLabel="No dishes are published yet."
        />
      </Panel>
    </div>
  );
}
