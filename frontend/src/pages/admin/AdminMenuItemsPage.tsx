import { useEffect, useMemo, useState, type FormEvent } from "react";
import { AnimatePresence, motion } from "framer-motion";
import { Pencil, Plus, Search, Trash2 } from "lucide-react";
import api from "@/lib/api";
import type { MenuCategory, MenuItem } from "@/types/api";
import { formatCedis, resolveDishImage } from "@/lib/hospitality";
import MenuItemEditModal from "@/components/admin/menu/MenuItemEditModal";
import { EmptyState, PageHeader, Panel, StatusPill, TableShell, Td, Th, buttonDanger, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminMenuItemsPage() {
  const [items, setItems] = useState<MenuItem[]>([]);
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [name, setName] = useState("");
  const [categoryId, setCategoryId] = useState<number>(1);
  const [price, setPrice] = useState("");
  const [description, setDescription] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [search, setSearch] = useState("");
  const [filterCategory, setFilterCategory] = useState<"all" | number>("all");
  const [editing, setEditing] = useState<MenuItem | null>(null);
  const [deleting, setDeleting] = useState<MenuItem | null>(null);
  const [deleteError, setDeleteError] = useState("");
  const [deletingBusy, setDeletingBusy] = useState(false);

  const load = async () => {
    const [iRes, cRes] = await Promise.all([
      api.get<{ data: MenuItem[] }>("/admin/menu/items", { params: { per_page: 100 } }),
      api.get<{ data: MenuCategory[] }>("/admin/menu/categories"),
    ]);
    // Admin endpoints expose the raw `category_id` column; the rest of the UI
    // reads `menu_category_id`, so normalise once here.
    setItems((iRes.data.data || []).map((item) => ({ ...item, menu_category_id: item.category_id ?? item.menu_category_id })));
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
    setError("");
    try {
      await api.post("/admin/menu/items", {
        category_id: categoryId,
        name,
        price: Number(price),
        description,
      });
      setName("");
      setPrice("");
      setDescription("");
      await load();
    } catch (err) {
      const message = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response?.data;
      setError(Object.values(message?.errors ?? {})[0]?.[0] || message?.message || "We could not create this item.");
    } finally {
      setBusy(false);
    }
  };

  const toggleAvailability = async (item: MenuItem) => {
    setError("");
    try {
      await api.patch(`/admin/menu/items/${item.id}/availability`, { is_available: !item.is_available });
      await load();
    } catch {
      setError("We could not update availability for this item.");
    }
  };

  const confirmDelete = async () => {
    if (!deleting) return;
    setDeletingBusy(true);
    setDeleteError("");
    try {
      await api.delete(`/admin/menu/items/${deleting.id}`);
      setDeleting(null);
      await load();
    } catch (err) {
      const message = (err as { response?: { data?: { message?: string } } }).response?.data?.message;
      setDeleteError(message || "We could not delete this item.");
    } finally {
      setDeletingBusy(false);
    }
  };

  const categoryName = (id: number) => categories.find((c) => c.id === id)?.name || "Menu";

  const visibleItems = useMemo(() => {
    const needle = search.trim().toLowerCase();
    return items.filter((item) => {
      if (filterCategory !== "all" && item.menu_category_id !== filterCategory) return false;
      if (!needle) return true;
      return `${item.name} ${item.description ?? ""}`.toLowerCase().includes(needle);
    });
  }, [items, search, filterCategory]);

  return (
    <div className="space-y-6">
      <PageHeader title="Menu Items" subtitle="Add dishes, edit prices, control availability and retire items safely." />

      {error && (
        <div role="alert" className="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">{error}</div>
      )}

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
            min="0.01"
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
        <div className="mb-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex flex-1 flex-col gap-2 sm:flex-row">
            <label className="relative flex-1">
              <span className="sr-only">Search menu items</span>
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" />
              <input value={search} onChange={(e) => setSearch(e.target.value)} placeholder="Search dishes…" className={`${inputClass} pl-9`} />
            </label>
            <label className="sm:w-56">
              <span className="sr-only">Filter by category</span>
              <select value={filterCategory} onChange={(e) => setFilterCategory(e.target.value === "all" ? "all" : Number(e.target.value))} className={inputClass}>
                <option value="all">All categories</option>
                {categories.map((category) => (
                  <option key={category.id} value={category.id}>{category.name}</option>
                ))}
              </select>
            </label>
          </div>
          <p className="text-xs font-semibold text-[var(--color-text-secondary)]">{visibleItems.length} of {items.length} items</p>
        </div>

        {visibleItems.length === 0 ? (
          <EmptyState message={items.length === 0 ? "No menu items yet. Add the first dish above." : "No dishes match this search."} />
        ) : (
          <>
            {/* Desktop Table */}
            <div className="hidden md:block">
              <TableShell>
                <thead>
                  <tr>
                    <Th>Dish</Th>
                    <Th>Category</Th>
                    <Th>Price</Th>
                    <Th>Availability</Th>
                    <Th>Actions</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {visibleItems.map((item) => (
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
                            <p className="line-clamp-1 text-xs text-[var(--color-text-secondary)]">{item.description}</p>
                          </div>
                        </div>
                      </Td>
                      <Td className="text-[var(--color-text-secondary)]">{categoryName(item.menu_category_id)}</Td>
                      <Td className="tabular-nums font-bold">{formatCedis(item.price)}</Td>
                      <Td>
                        <StatusPill label={item.is_available ? "Available" : "Unavailable"} tone={item.is_available ? "success" : "danger"} />
                      </Td>
                      <Td>
                        <div className="flex flex-wrap gap-2">
                          <button type="button" onClick={() => setEditing(item)} className={`${buttonSecondary} !min-h-[36px] !px-3 !text-xs`}>
                            <Pencil className="h-3.5 w-3.5" /> Edit
                          </button>
                          <button type="button" onClick={() => void toggleAvailability(item)} className={`${buttonSecondary} !min-h-[36px] !px-3 !text-xs`}>
                            {item.is_available ? "Mark 86'd" : "Mark Available"}
                          </button>
                          <button type="button" onClick={() => { setDeleting(item); setDeleteError(""); }} className={`${buttonDanger} !min-h-[36px] !px-3 !text-xs`}>
                            <Trash2 className="h-3.5 w-3.5" /> Delete
                          </button>
                        </div>
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            </div>

            {/* Mobile Dish Cards */}
            <div className="space-y-3 md:hidden">
              {visibleItems.map((item) => (
                <div
                  key={item.id}
                  className="space-y-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5"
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
                      {item.description && <p className="mt-1 line-clamp-2 text-xs text-[var(--color-text-secondary)]">{item.description}</p>}
                    </div>
                  </div>
                  <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--color-border)] pt-2.5">
                    <span className="font-display tabular-nums text-sm font-extrabold text-[var(--color-text)]">{formatCedis(item.price)}</span>
                    <div className="flex flex-wrap gap-2">
                      <button type="button" onClick={() => setEditing(item)} className={`${buttonSecondary} !min-h-[38px] !px-3 !text-xs`}>
                        <Pencil className="h-3.5 w-3.5" /> Edit
                      </button>
                      <button type="button" onClick={() => void toggleAvailability(item)} className={`${buttonSecondary} !min-h-[38px] !px-3 !text-xs`}>
                        {item.is_available ? "Mark 86'd" : "Mark Available"}
                      </button>
                      <button type="button" onClick={() => { setDeleting(item); setDeleteError(""); }} className={`${buttonDanger} !min-h-[38px] !px-3 !text-xs`}>
                        <Trash2 className="h-3.5 w-3.5" /> Delete
                      </button>
                    </div>
                  </div>
                </div>
              ))}
            </div>
          </>
        )}
      </Panel>

      {editing && (
        <MenuItemEditModal
          item={editing}
          categories={categories}
          onClose={() => setEditing(null)}
          onSaved={() => void load()}
        />
      )}

      <AnimatePresence>
        {deleting && (
          <motion.div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/45 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="delete-menu-item-title"
            initial={{ opacity: 0 }}
            animate={{ opacity: 1 }}
            exit={{ opacity: 0 }}
            transition={{ duration: 0.18 }}
          >
            <motion.div
              className="w-full max-w-md rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xl"
              initial={{ opacity: 0, y: 20, scale: 0.96 }}
              animate={{ opacity: 1, y: 0, scale: 1 }}
              exit={{ opacity: 0, y: 12, scale: 0.98 }}
              transition={{ type: "spring", stiffness: 420, damping: 32 }}
            >
            <h2 id="delete-menu-item-title" className="font-display text-lg font-extrabold text-[var(--color-text)]">Delete {deleting.name}?</h2>
            <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
              This permanently removes the dish from the live menu. If it appears in historical orders, recipes or weekly menus, the server will block the delete and ask you to mark it unavailable instead.
            </p>
            {deleteError && (
              <p role="alert" className="mt-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">{deleteError}</p>
            )}
            <div className="mt-5 flex justify-end gap-2">
              <button type="button" onClick={() => setDeleting(null)} className={buttonSecondary}>Cancel</button>
              <button type="button" onClick={() => void confirmDelete()} disabled={deletingBusy} className={buttonDanger}>
                {deletingBusy ? "Deleting…" : "Delete item"}
              </button>
            </div>
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  );
}
