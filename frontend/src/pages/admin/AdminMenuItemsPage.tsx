import { useEffect, useState, type FormEvent } from "react";
import { Plus } from "lucide-react";
import api from "@/lib/api";
import type { MenuCategory, MenuItem } from "@/types/api";
import { formatCedis, resolveDishImage } from "@/lib/hospitality";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminMenuItemsPage() {
  const [items, setItems] = useState<MenuItem[]>([]);
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [name, setName] = useState("");
  const [categoryId, setCategoryId] = useState<number>(1);
  const [price, setPrice] = useState("");
  const [description, setDescription] = useState("");
  const [busy, setBusy] = useState(false);

  const load = async () => {
    const [iRes, cRes] = await Promise.all([
      api.get<{ data: MenuItem[] }>("/admin/menu/items"),
      api.get<{ data: MenuCategory[] }>("/admin/menu/categories"),
    ]);
    setItems(iRes.data.data || []);
    const cats = cRes.data.data || [];
    setCategories(cats);
    if (cats[0]) setCategoryId((prev) => prev || cats[0].id);
  };

  useEffect(() => {
    void load();
  }, []);

  const createItem = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      await api.post("/admin/menu/items", {
        menu_category_id: categoryId,
        name,
        price: Number(price),
        description,
      });
      setName("");
      setPrice("");
      setDescription("");
      await load();
    } finally {
      setBusy(false);
    }
  };

  const toggleAvailability = async (item: MenuItem) => {
    await api.patch(`/admin/menu/items/${item.id}/availability`, { is_available: !item.is_available });
    await load();
  };

  const categoryName = (id: number) => categories.find((c) => c.id === id)?.name || "Menu";

  return (
    <div className="space-y-6">
      <PageHeader title="Menu Items" subtitle="Add dishes, set Ghana Cedi prices, and toggle live kitchen availability." />

      <Panel>
        <form onSubmit={createItem} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
          <input required value={name} onChange={(e) => setName(e.target.value)} placeholder="Dish name" className={inputClass} />
          <select value={categoryId} onChange={(e) => setCategoryId(Number(e.target.value))} className={inputClass}>
            {categories.map((c) => (
              <option key={c.id} value={c.id}>
                {c.name}
              </option>
            ))}
          </select>
          <input
            required
            type="number"
            min="1"
            step="0.01"
            value={price}
            onChange={(e) => setPrice(e.target.value)}
            placeholder="Price (GHS)"
            className={inputClass}
          />
          <input value={description} onChange={(e) => setDescription(e.target.value)} placeholder="Description" className={inputClass} />
          <button type="submit" disabled={busy} className={buttonPrimary}>
            <Plus className="h-4 w-4" /> {busy ? "Saving..." : "Add Dish"}
          </button>
        </form>
      </Panel>

      <Panel>
        {/* Desktop Table */}
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Dish</Th>
                <Th>Category</Th>
                <Th>Price</Th>
                <Th>Availability</Th>
                <Th>Action</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {items.map((item) => (
                <tr key={item.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td>
                    <div className="flex items-center gap-3">
                      <img
                        src={resolveDishImage(item.image_url, item.menu_category_id, item.slug)}
                        alt={item.name}
                        className="h-11 w-11 shrink-0 rounded-xl object-cover"
                      />
                      <div>
                        <p className="font-semibold text-[var(--color-text)]">{item.name}</p>
                        <p className="text-xs text-[var(--color-text-secondary)] line-clamp-1">{item.description}</p>
                      </div>
                    </div>
                  </Td>
                  <Td className="text-[var(--color-text-secondary)]">{categoryName(item.menu_category_id)}</Td>
                  <Td className="tabular-nums font-bold">{formatCedis(item.price)}</Td>
                  <Td>
                    <StatusPill label={item.is_available ? "Available" : "Unavailable"} tone={item.is_available ? "success" : "danger"} />
                  </Td>
                  <Td>
                    <button type="button" onClick={() => void toggleAvailability(item)} className={buttonSecondary}>
                      {item.is_available ? "Mark 86'd" : "Mark Available"}
                    </button>
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        {/* Mobile Dish Cards */}
        <div className="space-y-3 md:hidden">
          {items.map((item) => (
            <div
              key={item.id}
              className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5 space-y-3"
            >
              <div className="flex items-start gap-3">
                <img
                  src={resolveDishImage(item.image_url, item.menu_category_id, item.slug)}
                  alt={item.name}
                  className="h-14 w-14 shrink-0 rounded-xl object-cover"
                />
                <div className="min-w-0 flex-1">
                  <div className="flex items-start justify-between gap-2">
                    <p className="font-display text-sm font-bold text-[var(--color-text)]">{item.name}</p>
                    <StatusPill label={item.is_available ? "Available" : "86'd"} tone={item.is_available ? "success" : "danger"} />
                  </div>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{categoryName(item.menu_category_id)}</p>
                  {item.description && <p className="mt-1 text-xs text-[var(--color-text-secondary)] line-clamp-2">{item.description}</p>}
                </div>
              </div>
              <div className="flex items-center justify-between gap-3 border-t border-[var(--color-border)] pt-2.5">
                <span className="font-display tabular-nums text-sm font-extrabold text-[var(--color-text)]">{formatCedis(item.price)}</span>
                <button type="button" onClick={() => void toggleAvailability(item)} className={`${buttonSecondary} !min-h-[38px] !px-3 !text-xs`}>
                  {item.is_available ? "Mark 86'd" : "Mark Available"}
                </button>
              </div>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
