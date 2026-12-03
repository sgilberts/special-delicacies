import { useCallback, useEffect, useMemo, useState } from "react";
import { Loader2, Pencil, Plus, Power, RefreshCw } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { useToast } from "@/components/ui/useToast";
import {
  apiMessage,
  formatQuantity,
  type Paged,
  type PageMeta,
  type StockCategory,
  type StockItemSummary,
  type StockLocation,
  type StockUnit,
} from "@/lib/inventory";
import {
  ErrorBanner,
  Field,
  LoadingState,
  Modal,
  PageHeader,
  Pager,
  Panel,
  StatusPill,
  TableShell,
  Tabs,
  Td,
  Th,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";

type TabKey = "items" | "catalogue";

interface ItemFormState {
  sku: string;
  name: string;
  description: string;
  stock_category_id: string;
  base_unit_id: string;
  tracks_batches: boolean;
  tracks_expiry: boolean;
  minimum_stock_quantity: string;
  notes: string;
  is_active: boolean;
}

const emptyItemForm: ItemFormState = {
  sku: "",
  name: "",
  description: "",
  stock_category_id: "",
  base_unit_id: "",
  tracks_batches: false,
  tracks_expiry: false,
  minimum_stock_quantity: "",
  notes: "",
  is_active: true,
};

export default function AdminStockItemsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];
  const canManage = hasAnyPermission(permissions, ["inventory.manage_items"], user?.roles);
  const canManageLocations = hasAnyPermission(permissions, ["inventory.manage_locations"], user?.roles);

  const [tab, setTab] = useState<TabKey>("items");

  const [items, setItems] = useState<StockItemSummary[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState("");
  const [categoryFilter, setCategoryFilter] = useState("");
  const [statusFilter, setStatusFilter] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [categories, setCategories] = useState<StockCategory[]>([]);
  const [locations, setLocations] = useState<StockLocation[]>([]);
  const [units, setUnits] = useState<StockUnit[]>([]);

  const [itemModal, setItemModal] = useState<{ open: boolean; item: StockItemSummary | null }>({ open: false, item: null });
  const [itemForm, setItemForm] = useState<ItemFormState>(emptyItemForm);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState("");

  const [categoryModal, setCategoryModal] = useState<{ open: boolean; category: StockCategory | null }>({ open: false, category: null });
  const [categoryForm, setCategoryForm] = useState({ name: "", description: "", is_active: true });

  const [locationModal, setLocationModal] = useState<{ open: boolean; location: StockLocation | null }>({ open: false, location: null });
  const [locationForm, setLocationForm] = useState({ code: "", name: "", description: "", is_active: true });

  const loadCatalogue = useCallback(async () => {
    try {
      const [categoryResponse, locationResponse, unitResponse] = await Promise.all([
        api.get<{ data: StockCategory[] }>("/admin/inventory/catalogue/categories"),
        api.get<{ data: StockLocation[] }>("/admin/inventory/catalogue/locations"),
        api.get<{ data: StockUnit[] }>("/admin/inventory/catalogue/units"),
      ]);
      setCategories(categoryResponse.data.data);
      setLocations(locationResponse.data.data);
      setUnits(unitResponse.data.data.filter((unit) => unit.is_active));
    } catch (requestError) {
      setError(apiMessage(requestError, "The stock catalogue could not be loaded."));
    }
  }, []);

  const loadItems = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<Paged<StockItemSummary>>("/admin/inventory/items", {
        params: {
          page,
          per_page: 25,
          ...(search ? { search } : {}),
          ...(categoryFilter ? { category_id: categoryFilter } : {}),
          ...(statusFilter ? { status: statusFilter } : {}),
        },
      });
      setItems(response.data.data);
      setMeta(response.data.meta);
    } catch (requestError) {
      setError(apiMessage(requestError, "Stock items could not be loaded."));
    } finally {
      setLoading(false);
    }
  }, [page, search, categoryFilter, statusFilter]);

  useEffect(() => {
    void loadCatalogue();
  }, [loadCatalogue]);

  useEffect(() => {
    void loadItems();
  }, [loadItems]);

  const openCreate = () => {
    setItemForm({ ...emptyItemForm, stock_category_id: categories[0] ? String(categories[0].id) : "", base_unit_id: units[0] ? String(units[0].id) : "" });
    setFormError("");
    setItemModal({ open: true, item: null });
  };

  const openEdit = (item: StockItemSummary) => {
    setItemForm({
      sku: item.sku,
      name: item.name,
      description: "",
      stock_category_id: String(item.category_id),
      base_unit_id: String(item.base_unit_id),
      tracks_batches: item.tracks_batches,
      tracks_expiry: item.tracks_expiry,
      minimum_stock_quantity: item.minimum_stock_quantity ?? "",
      notes: "",
      is_active: item.is_active,
    });
    setFormError("");
    setItemModal({ open: true, item });
  };

  const saveItem = async () => {
    setSaving(true);
    setFormError("");
    try {
      const payload = {
        sku: itemForm.sku.trim(),
        name: itemForm.name.trim(),
        description: itemForm.description.trim() || null,
        stock_category_id: Number(itemForm.stock_category_id),
        base_unit_id: Number(itemForm.base_unit_id),
        tracks_batches: itemForm.tracks_batches,
        tracks_expiry: itemForm.tracks_expiry,
        minimum_stock_quantity: itemForm.minimum_stock_quantity === "" ? null : itemForm.minimum_stock_quantity,
        notes: itemForm.notes.trim() || null,
        is_active: itemForm.is_active,
      };
      if (itemModal.item) {
        await api.put(`/admin/inventory/items/${itemModal.item.id}`, payload);
        success("Stock item updated.");
      } else {
        await api.post("/admin/inventory/items", payload);
        success("Stock item created.");
      }
      setItemModal({ open: false, item: null });
      await loadItems();
    } catch (requestError) {
      setFormError(apiMessage(requestError, "The stock item could not be saved."));
    } finally {
      setSaving(false);
    }
  };

  const toggleItem = async (item: StockItemSummary) => {
    try {
      await api.patch(`/admin/inventory/items/${item.id}/status`, { is_active: !item.is_active });
      success(item.is_active ? "Stock item deactivated." : "Stock item activated.");
      await loadItems();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The stock item status could not be changed."));
    }
  };

  const saveCategory = async () => {
    setSaving(true);
    setFormError("");
    try {
      const payload = { name: categoryForm.name.trim(), description: categoryForm.description.trim() || null, is_active: categoryForm.is_active };
      if (categoryModal.category) {
        await api.put(`/admin/inventory/catalogue/categories/${categoryModal.category.id}`, payload);
        success("Stock category updated.");
      } else {
        await api.post("/admin/inventory/catalogue/categories", payload);
        success("Stock category created.");
      }
      setCategoryModal({ open: false, category: null });
      await loadCatalogue();
    } catch (requestError) {
      setFormError(apiMessage(requestError, "The stock category could not be saved."));
    } finally {
      setSaving(false);
    }
  };

  const saveLocation = async () => {
    setSaving(true);
    setFormError("");
    try {
      const payload = {
        code: locationForm.code.trim(),
        name: locationForm.name.trim(),
        description: locationForm.description.trim() || null,
        is_active: locationForm.is_active,
      };
      if (locationModal.location) {
        const { code: _code, ...rest } = payload;
        await api.put(`/admin/inventory/catalogue/locations/${locationModal.location.id}`, rest);
        success("Stock location updated.");
      } else {
        await api.post("/admin/inventory/catalogue/locations", payload);
        success("Stock location created.");
      }
      setLocationModal({ open: false, location: null });
      await loadCatalogue();
    } catch (requestError) {
      setFormError(apiMessage(requestError, "The stock location could not be saved."));
    } finally {
      setSaving(false);
    }
  };

  const deactivateLocation = async (location: StockLocation) => {
    try {
      await api.post(`/admin/inventory/catalogue/locations/${location.id}/deactivate`);
      success("Stock location deactivated. Its history is preserved.");
      await loadCatalogue();
    } catch (requestError) {
      toastError(apiMessage(requestError, "The stock location could not be deactivated."));
    }
  };

  const activeCategories = useMemo(() => categories.filter((category) => category.is_active), [categories]);

  return (
    <div>
      <PageHeader
        title="Stock items"
        subtitle="The controlled stock catalogue, its categories, units and locations."
        actions={
          <>
            <button type="button" className={buttonSecondary} onClick={() => void loadItems()} disabled={loading}>
              <RefreshCw className={`h-4 w-4 ${loading ? "animate-spin" : ""}`} /> Refresh
            </button>
            {tab === "items" && canManage && (
              <button type="button" className={buttonPrimary} onClick={openCreate}>
                <Plus className="h-4 w-4" /> New item
              </button>
            )}
          </>
        }
      />

      <Tabs
        tabs={[
          { key: "items", label: "Items" },
          { key: "catalogue", label: "Categories & locations" },
        ]}
        active={tab}
        onChange={setTab}
      />

      <ErrorBanner message={error} />

      {tab === "items" ? (
        <Panel>
          <div className="mb-4 grid gap-2 sm:grid-cols-3">
            <input
              className={inputClass}
              placeholder="Search name or SKU"
              value={search}
              onChange={(event) => {
                setPage(1);
                setSearch(event.target.value);
              }}
            />
            <select
              className={inputClass}
              value={categoryFilter}
              onChange={(event) => {
                setPage(1);
                setCategoryFilter(event.target.value);
              }}
            >
              <option value="">All categories</option>
              {categories.map((category) => (
                <option key={category.id} value={category.id}>
                  {category.name}
                </option>
              ))}
            </select>
            <select
              className={inputClass}
              value={statusFilter}
              onChange={(event) => {
                setPage(1);
                setStatusFilter(event.target.value);
              }}
            >
              <option value="">All statuses</option>
              <option value="active">Active</option>
              <option value="inactive">Inactive</option>
            </select>
          </div>

          {loading ? (
            <LoadingState />
          ) : items.length === 0 ? (
            <p className="py-8 text-center text-sm text-[var(--color-text-secondary)]">No stock item matches these filters.</p>
          ) : (
            <>
              <TableShell>
                <thead>
                  <tr>
                    <Th>SKU</Th>
                    <Th>Item</Th>
                    <Th>Category</Th>
                    <Th>Base unit</Th>
                    <Th className="text-right">Minimum</Th>
                    <Th>Tracking</Th>
                    <Th>Status</Th>
                    <Th />
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {items.map((item) => (
                    <tr key={item.id}>
                      <Td className="font-mono text-xs">{item.sku}</Td>
                      <Td className="font-semibold">{item.name}</Td>
                      <Td>{item.category ?? "—"}</Td>
                      <Td>{item.base_unit ?? "—"}</Td>
                      <Td className="text-right">{formatQuantity(item.minimum_stock_quantity)}</Td>
                      <Td className="text-xs text-[var(--color-text-secondary)]">
                        {[item.tracks_batches ? "Batches" : null, item.tracks_expiry ? "Expiry" : null].filter(Boolean).join(" · ") || "—"}
                      </Td>
                      <Td>
                        <StatusPill label={item.is_active ? "Active" : "Inactive"} tone={item.is_active ? "success" : "neutral"} />
                      </Td>
                      <Td>
                        {canManage && (
                          <div className="flex justify-end gap-1">
                            <button type="button" className={buttonSecondary} onClick={() => openEdit(item)} title="Edit item">
                              <Pencil className="h-3.5 w-3.5" />
                            </button>
                            <button type="button" className={buttonSecondary} onClick={() => void toggleItem(item)} title="Toggle status">
                              <Power className="h-3.5 w-3.5" />
                            </button>
                          </div>
                        )}
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
              <Pager meta={meta} onPage={setPage} />
            </>
          )}
        </Panel>
      ) : (
        <div className="grid gap-4 lg:grid-cols-2">
          <Panel>
            <div className="mb-3 flex items-center justify-between gap-2">
              <h2 className="text-sm font-bold text-[var(--color-text)]">Stock categories</h2>
              {canManage && (
                <button
                  type="button"
                  className={buttonSecondary}
                  onClick={() => {
                    setCategoryForm({ name: "", description: "", is_active: true });
                    setFormError("");
                    setCategoryModal({ open: true, category: null });
                  }}
                >
                  <Plus className="h-3.5 w-3.5" /> New
                </button>
              )}
            </div>
            <TableShell>
              <thead>
                <tr>
                  <Th>Name</Th>
                  <Th className="text-right">Items</Th>
                  <Th>Status</Th>
                  <Th />
                </tr>
              </thead>
              <tbody className="divide-y divide-[var(--color-border)]">
                {categories.map((category) => (
                  <tr key={category.id}>
                    <Td>
                      <span className="font-semibold">{category.name}</span>
                      {category.description && <span className="block text-xs text-[var(--color-text-secondary)]">{category.description}</span>}
                    </Td>
                    <Td className="text-right">{category.items_count}</Td>
                    <Td>
                      <StatusPill label={category.is_active ? "Active" : "Inactive"} tone={category.is_active ? "success" : "neutral"} />
                    </Td>
                    <Td>
                      {canManage && (
                        <button
                          type="button"
                          className={buttonSecondary}
                          onClick={() => {
                            setCategoryForm({ name: category.name, description: category.description ?? "", is_active: category.is_active });
                            setFormError("");
                            setCategoryModal({ open: true, category });
                          }}
                        >
                          <Pencil className="h-3.5 w-3.5" />
                        </button>
                      )}
                    </Td>
                  </tr>
                ))}
              </tbody>
            </TableShell>
          </Panel>

          <Panel>
            <div className="mb-3 flex items-center justify-between gap-2">
              <h2 className="text-sm font-bold text-[var(--color-text)]">Stock locations</h2>
              {canManageLocations && (
                <button
                  type="button"
                  className={buttonSecondary}
                  onClick={() => {
                    setLocationForm({ code: "", name: "", description: "", is_active: true });
                    setFormError("");
                    setLocationModal({ open: true, location: null });
                  }}
                >
                  <Plus className="h-3.5 w-3.5" /> New
                </button>
              )}
            </div>
            <TableShell>
              <thead>
                <tr>
                  <Th>Code</Th>
                  <Th>Location</Th>
                  <Th className="text-right">Balances</Th>
                  <Th>Status</Th>
                  <Th />
                </tr>
              </thead>
              <tbody className="divide-y divide-[var(--color-border)]">
                {locations.map((location) => (
                  <tr key={location.id}>
                    <Td className="font-mono text-xs">{location.code}</Td>
                    <Td className="font-semibold">{location.name}</Td>
                    <Td className="text-right">{location.balances_count}</Td>
                    <Td>
                      <StatusPill label={location.is_active ? "Active" : "Inactive"} tone={location.is_active ? "success" : "neutral"} />
                    </Td>
                    <Td>
                      {canManageLocations && (
                        <div className="flex justify-end gap-1">
                          <button
                            type="button"
                            className={buttonSecondary}
                            onClick={() => {
                              setLocationForm({ code: location.code, name: location.name, description: location.description ?? "", is_active: location.is_active });
                              setFormError("");
                              setLocationModal({ open: true, location });
                            }}
                          >
                            <Pencil className="h-3.5 w-3.5" />
                          </button>
                          {location.is_active && (
                            <button type="button" className={buttonSecondary} onClick={() => void deactivateLocation(location)} title="Deactivate">
                              <Power className="h-3.5 w-3.5" />
                            </button>
                          )}
                        </div>
                      )}
                    </Td>
                  </tr>
                ))}
              </tbody>
            </TableShell>
          </Panel>
        </div>
      )}

      {itemModal.open && (
        <Modal
          title={itemModal.item ? `Edit ${itemModal.item.name}` : "New stock item"}
          onClose={() => setItemModal({ open: false, item: null })}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setItemModal({ open: false, item: null })}>
                Cancel
              </button>
              <button type="button" className={buttonPrimary} onClick={() => void saveItem()} disabled={saving}>
                {saving && <Loader2 className="h-4 w-4 animate-spin" />} Save item
              </button>
            </>
          }
        >
          <ErrorBanner message={formError} />
          <div className="grid gap-3 sm:grid-cols-2">
            <Field label="SKU">
              <input className={inputClass} value={itemForm.sku} onChange={(event) => setItemForm({ ...itemForm, sku: event.target.value })} />
            </Field>
            <Field label="Name">
              <input className={inputClass} value={itemForm.name} onChange={(event) => setItemForm({ ...itemForm, name: event.target.value })} />
            </Field>
            <Field label="Category">
              <select
                className={inputClass}
                value={itemForm.stock_category_id}
                onChange={(event) => setItemForm({ ...itemForm, stock_category_id: event.target.value })}
              >
                <option value="">Select category</option>
                {activeCategories.map((category) => (
                  <option key={category.id} value={category.id}>
                    {category.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Base unit">
              <select className={inputClass} value={itemForm.base_unit_id} onChange={(event) => setItemForm({ ...itemForm, base_unit_id: event.target.value })}>
                <option value="">Select unit</option>
                {units.map((unit) => (
                  <option key={unit.id} value={unit.id}>
                    {unit.code} — {unit.name}
                  </option>
                ))}
              </select>
            </Field>
            <Field label="Minimum stock" hint="Low stock is measured against this threshold.">
              <input
                type="number"
                min="0"
                step="0.001"
                className={inputClass}
                value={itemForm.minimum_stock_quantity}
                onChange={(event) => setItemForm({ ...itemForm, minimum_stock_quantity: event.target.value })}
              />
            </Field>
            <Field label="Status">
              <select
                className={inputClass}
                value={itemForm.is_active ? "1" : "0"}
                onChange={(event) => setItemForm({ ...itemForm, is_active: event.target.value === "1" })}
              >
                <option value="1">Active</option>
                <option value="0">Inactive</option>
              </select>
            </Field>
            <Field label="Description">
              <input className={inputClass} value={itemForm.description} onChange={(event) => setItemForm({ ...itemForm, description: event.target.value })} />
            </Field>
            <Field label="Notes">
              <input className={inputClass} value={itemForm.notes} onChange={(event) => setItemForm({ ...itemForm, notes: event.target.value })} />
            </Field>
          </div>
          <div className="mt-3 flex flex-wrap gap-4">
            <label className="flex items-center gap-2 text-sm text-[var(--color-text)]">
              <input type="checkbox" checked={itemForm.tracks_batches} onChange={(event) => setItemForm({ ...itemForm, tracks_batches: event.target.checked })} />
              Batch tracked
            </label>
            <label className="flex items-center gap-2 text-sm text-[var(--color-text)]">
              <input type="checkbox" checked={itemForm.tracks_expiry} onChange={(event) => setItemForm({ ...itemForm, tracks_expiry: event.target.checked })} />
              Expiry tracked
            </label>
          </div>
          {itemModal.item && (
            <p className="mt-3 text-xs text-[var(--color-text-secondary)]">
              The base unit cannot change once movements exist. Historical movements keep the unit they were posted in.
            </p>
          )}
        </Modal>
      )}

      {categoryModal.open && (
        <Modal
          title={categoryModal.category ? "Edit stock category" : "New stock category"}
          onClose={() => setCategoryModal({ open: false, category: null })}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setCategoryModal({ open: false, category: null })}>
                Cancel
              </button>
              <button type="button" className={buttonPrimary} onClick={() => void saveCategory()} disabled={saving}>
                {saving && <Loader2 className="h-4 w-4 animate-spin" />} Save category
              </button>
            </>
          }
        >
          <ErrorBanner message={formError} />
          <div className="space-y-3">
            <Field label="Name">
              <input className={inputClass} value={categoryForm.name} onChange={(event) => setCategoryForm({ ...categoryForm, name: event.target.value })} />
            </Field>
            <Field label="Description">
              <input
                className={inputClass}
                value={categoryForm.description}
                onChange={(event) => setCategoryForm({ ...categoryForm, description: event.target.value })}
              />
            </Field>
            <label className="flex items-center gap-2 text-sm text-[var(--color-text)]">
              <input type="checkbox" checked={categoryForm.is_active} onChange={(event) => setCategoryForm({ ...categoryForm, is_active: event.target.checked })} />
              Active
            </label>
          </div>
        </Modal>
      )}

      {locationModal.open && (
        <Modal
          title={locationModal.location ? "Edit stock location" : "New stock location"}
          onClose={() => setLocationModal({ open: false, location: null })}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setLocationModal({ open: false, location: null })}>
                Cancel
              </button>
              <button type="button" className={buttonPrimary} onClick={() => void saveLocation()} disabled={saving}>
                {saving && <Loader2 className="h-4 w-4 animate-spin" />} Save location
              </button>
            </>
          }
        >
          <ErrorBanner message={formError} />
          <div className="space-y-3">
            <Field label="Code" hint={locationModal.location ? "A location code cannot be changed." : undefined}>
              <input
                className={inputClass}
                value={locationForm.code}
                disabled={Boolean(locationModal.location)}
                onChange={(event) => setLocationForm({ ...locationForm, code: event.target.value })}
              />
            </Field>
            <Field label="Name">
              <input className={inputClass} value={locationForm.name} onChange={(event) => setLocationForm({ ...locationForm, name: event.target.value })} />
            </Field>
            <Field label="Description">
              <input
                className={inputClass}
                value={locationForm.description}
                onChange={(event) => setLocationForm({ ...locationForm, description: event.target.value })}
              />
            </Field>
            <label className="flex items-center gap-2 text-sm text-[var(--color-text)]">
              <input type="checkbox" checked={locationForm.is_active} onChange={(event) => setLocationForm({ ...locationForm, is_active: event.target.checked })} />
              Active
            </label>
            <p className="text-xs text-[var(--color-text-secondary)]">Locations are deactivated, never deleted, once they hold history.</p>
          </div>
        </Modal>
      )}
    </div>
  );
}
