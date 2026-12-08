import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import type { MenuCategory, MenuItem } from "@/types/api";
import { formatCedis } from "@/lib/hospitality";
import { PageHeader, Panel, StatCard, StatusPill, TableShell, Td, Th } from "@/components/inventory/InventoryUi";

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
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Dish</Th>
                <Th>Price</Th>
                <Th>Status</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {(data?.items || []).map((item) => (
                <tr key={item.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td className="font-semibold">{item.name}</Td>
                  <Td className="tabular-nums font-bold">{formatCedis(item.price)}</Td>
                  <Td>
                    <StatusPill label={item.is_available ? "Available" : "86'd"} tone={item.is_available ? "success" : "danger"} />
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-2 md:hidden">
          {(data?.items || []).map((item) => (
            <div key={item.id} className="flex items-center justify-between gap-2 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3">
              <div>
                <p className="text-sm font-bold text-[var(--color-text)]">{item.name}</p>
                <p className="tabular-nums text-xs font-semibold text-[var(--color-accent)]">{formatCedis(item.price)}</p>
              </div>
              <StatusPill label={item.is_available ? "Available" : "86'd"} tone={item.is_available ? "success" : "danger"} />
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
