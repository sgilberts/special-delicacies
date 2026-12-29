import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Pencil, Plus, Search, Trash2 } from "lucide-react";
import api from "@/lib/api";
import type { MenuCategory, MenuItem, PaginationMeta } from "@/types/api";
import { formatCedis, resolveDishImage } from "@/lib/hospitality";
import MenuItemEditModal from "@/components/admin/menu/MenuItemEditModal";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import Tooltip from "@/components/ui/Tooltip";
import { DEFAULT_PAGE_SIZE, type PageSizeOption, type SortState } from "@/lib/tableModel";
import { PageHeader, Panel, StatusPill, buttonDanger, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminMenuItemsPage() {
  const [items, setItems] = useState<MenuItem[]>([]);
  const [meta, setMeta] = useState<PaginationMeta>({ current_page: 1, last_page: 1, per_page: DEFAULT_PAGE_SIZE, total: 0 });
  /** Every dish on the menu, whatever the search or category filter shows. */
  const [menuTotal, setMenuTotal] = useState(0);
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState<PageSizeOption>(DEFAULT_PAGE_SIZE);
  const [sort, setSort] = useState<SortState>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState("");
  const [reloadKey, setReloadKey] = useState(0);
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

  const reload = useCallback(() => setReloadKey((key) => key + 1), []);
  const needle = search.trim();

  useEffect(() => {
    let active = true;
    setLoading(true);
    api.get<{ data: MenuItem[]; meta: PaginationMeta }>("/admin/menu/items", {
      params: {
        page,
        per_page: pageSize,
        ...(needle ? { search: needle } : {}),
        ...(filterCategory !== "all" ? { category_id: filterCategory } : {}),
        ...(sort ? { sort_by: sort.key, sort_dir: sort.direction } : {}),
      },
    })
      .then(({ data }) => {
        if (!active) return;
        // Deleting the last dish on a page steps back to one that still exists.
        if (data.data.length === 0 && page > 1) {
          setPage(Math.max(1, Math.min(page - 1, data.meta.last_page)));
          return;
        }
        // Admin endpoints expose the raw `category_id` column; the rest of the UI
        // reads `menu_category_id`, so normalise once here.
        setItems(data.data.map((item) => ({ ...item, menu_category_id: item.category_id ?? item.menu_category_id })));
        setMeta(data.meta);
        setLoadError("");
      })
      .catch(() => {
        if (active) setLoadError("Menu items could not be loaded.");
      })
      .finally(() => {
        if (active) setLoading(false);
      });
    return () => {
      active = false;
    };
  }, [page, pageSize, sort, needle, filterCategory, reloadKey]);

  useEffect(() => {
    let active = true;
    Promise.all([
      api.get<{ data: MenuCategory[] }>("/admin/menu/categories"),
      api.get<{ meta: PaginationMeta }>("/admin/menu/items", { params: { per_page: 1 } }),
    ])
      .then(([categoryResponse, totalResponse]) => {
        if (!active) return;
        const cats = categoryResponse.data.data || [];
        setCategories(cats);
        if (cats[0]) setCategoryId((prev) => prev || cats[0].id);
        setMenuTotal(totalResponse.data.meta.total);
      })
      .catch(() => {
        if (active) setError("Menu categories could not be loaded.");
      });
    return () => {
      active = false;
    };
  }, [reloadKey]);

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
      reload();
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
      reload();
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
      reload();
    } catch (err) {
      const message = (err as { response?: { data?: { message?: string } } }).response?.data?.message;
      setDeleteError(message || "We could not delete this item.");
    } finally {
      setDeletingBusy(false);
    }
  };

  const categoryName = (id: number) => categories.find((c) => c.id === id)?.name || "Menu";

  // The API sorts and paginates; `sortValue` only marks the headers it accepts as sort keys.
  const columns: DataTableColumn<MenuItem>[] = [
    {
      key: "name",
      label: "Dish",
      cardTitle: true,
      sortValue: (item) => item.name,
      render: (item) => (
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
      ),
    },
    {
      key: "category",
      label: "Category",
      render: (item) => <span className="text-[var(--color-text-secondary)]">{categoryName(item.menu_category_id)}</span>,
    },
    {
      key: "price",
      label: "Price",
      align: "right",
      sortValue: (item) => item.price,
      render: (item) => <span className="tabular-nums font-bold">{formatCedis(item.price)}</span>,
    },
    {
      key: "is_available",
      label: "Availability",
      sortValue: (item) => Number(item.is_available),
      render: (item) => (
        <StatusPill label={item.is_available ? "Available" : "Unavailable"} tone={item.is_available ? "success" : "danger"} />
      ),
    },
    {
      key: "actions",
      label: "Actions",
      align: "right",
      cardActions: true,
      render: (item) => (
        <div className="flex flex-wrap justify-end gap-2">
          <Tooltip label={`Edit ${item.name}`}>
            <button
              type="button"
              onClick={() => setEditing(item)}
              aria-label={`Edit ${item.name}`}
              className={`${buttonSecondary} !min-h-[36px] !px-3 !text-xs`}
            >
              <Pencil className="h-3.5 w-3.5" /> Edit
            </button>
          </Tooltip>
          <Tooltip label={item.is_available ? `Take ${item.name} off the menu` : `Put ${item.name} back on the menu`}>
            <button
              type="button"
              onClick={() => void toggleAvailability(item)}
              aria-label={item.is_available ? `Mark ${item.name} as unavailable` : `Mark ${item.name} as available`}
              className={`${buttonSecondary} !min-h-[36px] !px-3 !text-xs`}
            >
              {item.is_available ? "Mark 86'd" : "Mark Available"}
            </button>
          </Tooltip>
          <Tooltip label={`Delete ${item.name}`}>
            <button
              type="button"
              onClick={() => {
                setDeleting(item);
                setDeleteError("");
              }}
              aria-label={`Delete ${item.name}`}
              className={`${buttonDanger} !min-h-[36px] !px-3 !text-xs`}
            >
              <Trash2 className="h-3.5 w-3.5" /> Delete
            </button>
          </Tooltip>
        </div>
      ),
    },
  ];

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
        <DataTable
          columns={columns}
          rows={items}
          rowKey={(item) => item.id}
          caption="Menu items"
          loading={loading}
          error={loadError}
          server={{
            page,
            pageCount: meta.last_page,
            total: meta.total,
            pageSize,
            sort,
            onPage: setPage,
            onPageSizeChange: (size) => { setPageSize(size); setPage(1); },
            onSort: (next) => { setSort(next); setPage(1); },
            busy: loading,
          }}
          emptyLabel={!needle && filterCategory === "all" ? "No menu items yet. Add the first dish above." : "No dishes match this search."}
          toolbar={
            <div className="flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
              <div className="flex flex-1 flex-col gap-2 sm:flex-row">
                <label className="relative flex-1">
                  <span className="sr-only">Search menu items</span>
                  <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" />
                  <input value={search} onChange={(e) => { setSearch(e.target.value); setPage(1); }} placeholder="Search dishes…" className={`${inputClass} pl-9`} />
                </label>
                <label className="sm:w-56">
                  <span className="sr-only">Filter by category</span>
                  <select value={filterCategory} onChange={(e) => { setFilterCategory(e.target.value === "all" ? "all" : Number(e.target.value)); setPage(1); }} className={inputClass}>
                    <option value="all">All categories</option>
                    {categories.map((category) => (
                      <option key={category.id} value={category.id}>{category.name}</option>
                    ))}
                  </select>
                </label>
              </div>
              <p className="text-xs font-semibold text-[var(--color-text-secondary)]">{meta.total} of {menuTotal} items</p>
            </div>
          }
        />
      </Panel>

      {editing && (
        <MenuItemEditModal
          item={editing}
          categories={categories}
          onClose={() => setEditing(null)}
          onSaved={() => reload()}
        />
      )}

      {deleting && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/45 p-4" role="dialog" aria-modal="true" aria-labelledby="delete-menu-item-title">
          <div className="w-full max-w-md rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xl">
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
          </div>
        </div>
      )}
    </div>
  );
}
