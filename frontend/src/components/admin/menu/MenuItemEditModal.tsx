import { useState, type FormEvent } from "react";
import { X } from "lucide-react";
import api from "@/lib/api";
import type { MenuCategory, MenuItem } from "@/types/api";
import { resolveDishImage } from "@/lib/hospitality";
import { buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

type Props = {
  item: MenuItem;
  categories: MenuCategory[];
  onClose: () => void;
  onSaved: () => void;
};

function firstError(error: unknown): string {
  const response = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response;
  const errors = response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0]?.[0];
    if (first) return first;
  }
  return response?.data?.message || "We could not save this menu item. Please try again.";
}

export default function MenuItemEditModal({ item, categories, onClose, onSaved }: Props) {
  const [name, setName] = useState(item.name);
  const [categoryId, setCategoryId] = useState(item.menu_category_id);
  const [price, setPrice] = useState(String(item.price));
  const [description, setDescription] = useState(item.description ?? "");
  const [isAvailable, setIsAvailable] = useState(item.is_available);
  const [sortOrder, setSortOrder] = useState(String(item.sort_order ?? 0));
  const [image, setImage] = useState<File | null>(null);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");

  async function submit(event: FormEvent) {
    event.preventDefault();
    setSaving(true);
    setError("");
    try {
      const form = new FormData();
      form.append("_method", "PUT");
      form.append("name", name);
      form.append("category_id", String(categoryId));
      form.append("price", price);
      form.append("description", description);
      form.append("is_available", isAvailable ? "1" : "0");
      form.append("sort_order", sortOrder);
      if (image) form.append("image", image);

      await api.post(`/admin/menu/items/${item.id}`, form, {
        headers: { "Content-Type": "multipart/form-data" },
      });
      onSaved();
      onClose();
    } catch (err) {
      setError(firstError(err));
    } finally {
      setSaving(false);
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/45 p-0 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-labelledby="edit-menu-item-title">
      <div className="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-t-3xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xl sm:rounded-2xl">
        <div className="mb-4 flex items-start justify-between gap-3">
          <div>
            <h2 id="edit-menu-item-title" className="font-display text-lg font-extrabold text-[var(--color-text)]">Edit menu item</h2>
            <p className="text-xs text-[var(--color-text-secondary)]">Prices and categories are validated by the server.</p>
          </div>
          <button type="button" onClick={onClose} aria-label="Close" className="grid h-9 w-9 place-items-center rounded-xl border border-[var(--color-border)] text-[var(--color-text)]">
            <X className="h-4 w-4" />
          </button>
        </div>

        {error && (
          <p role="alert" className="mb-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">{error}</p>
        )}

        <form onSubmit={submit} className="space-y-3.5">
          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Item name
            <input required value={name} onChange={(e) => setName(e.target.value)} className={`${inputClass} mt-1.5`} />
          </label>
          <div className="grid gap-3 sm:grid-cols-2">
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Category
              <select value={categoryId} onChange={(e) => setCategoryId(Number(e.target.value))} className={`${inputClass} mt-1.5`}>
                {categories.map((category) => (
                  <option key={category.id} value={category.id}>{category.name}</option>
                ))}
              </select>
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Price (GHS)
              <input required type="number" min="0.01" step="0.01" value={price} onChange={(e) => setPrice(e.target.value)} className={`${inputClass} mt-1.5`} />
            </label>
          </div>
          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Description
            <textarea rows={3} value={description} onChange={(e) => setDescription(e.target.value)} className={`${inputClass} mt-1.5`} />
          </label>
          <div className="grid gap-3 sm:grid-cols-2">
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Sort order
              <input type="number" min="0" value={sortOrder} onChange={(e) => setSortOrder(e.target.value)} className={`${inputClass} mt-1.5`} />
            </label>
            <label className="flex items-center gap-2 pt-6 text-sm font-semibold text-[var(--color-text)]">
              <input type="checkbox" checked={isAvailable} onChange={(e) => setIsAvailable(e.target.checked)} />
              Available for ordering
            </label>
          </div>

          <div className="flex items-center gap-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/50 p-3">
            <img src={resolveDishImage(item.image_url, item.menu_category_id, item.slug)} alt="" className="h-14 w-14 rounded-xl object-cover" />
            <div className="min-w-0 flex-1">
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Replace photograph
                <input type="file" accept="image/jpeg,image/png,image/webp" onChange={(e) => setImage(e.target.files?.[0] ?? null)} className="mt-1 block w-full text-xs text-[var(--color-text)]" />
              </label>
              <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">JPEG, PNG or WebP, up to 5MB.</p>
            </div>
          </div>

          <div className="flex justify-end gap-2 pt-1">
            <button type="button" onClick={onClose} className={buttonSecondary}>Cancel</button>
            <button type="submit" disabled={saving} className={buttonPrimary}>{saving ? "Saving…" : "Save changes"}</button>
          </div>
        </form>
      </div>
    </div>
  );
}
