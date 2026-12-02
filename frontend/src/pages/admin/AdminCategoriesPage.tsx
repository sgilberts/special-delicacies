import { useEffect, useState, type FormEvent } from "react";
import { Plus } from "lucide-react";
import api from "@/lib/api";
import type { MenuCategory } from "@/types/api";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminCategoriesPage() {
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [name, setName] = useState("");
  const [description, setDescription] = useState("");
  const [busy, setBusy] = useState(false);

  const load = async () => {
    const res = await api.get<{ data: MenuCategory[] }>("/admin/menu/categories");
    setCategories(res.data.data || []);
  };

  useEffect(() => {
    void load();
  }, []);

  const createCategory = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      await api.post("/admin/menu/categories", { name, description });
      setName("");
      setDescription("");
      await load();
    } finally {
      setBusy(false);
    }
  };

  const toggleStatus = async (cat: MenuCategory) => {
    await api.patch(`/admin/menu/categories/${cat.id}/status`, { is_active: !cat.is_active });
    await load();
  };

  return (
    <div className="space-y-6">
      <PageHeader title="Menu Categories" subtitle="Organise dishes across starters, mains, grills, drinks, and desserts." />

      <Panel>
        <form onSubmit={createCategory} className="grid gap-3 sm:grid-cols-3">
          <input required value={name} onChange={(e) => setName(e.target.value)} placeholder="Category name" className={inputClass} />
          <input value={description} onChange={(e) => setDescription(e.target.value)} placeholder="Short description" className={inputClass} />
          <button type="submit" disabled={busy} className={buttonPrimary}>
            <Plus className="h-4 w-4" /> {busy ? "Adding..." : "Add Category"}
          </button>
        </form>
      </Panel>

      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Category</Th>
                <Th>Description</Th>
                <Th>Status</Th>
                <Th>Action</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {categories.map((cat) => (
                <tr key={cat.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td className="font-semibold">{cat.name}</Td>
                  <Td className="text-[var(--color-text-secondary)]">{cat.description || "—"}</Td>
                  <Td>
                    <StatusPill label={cat.is_active ? "Active" : "Hidden"} tone={cat.is_active ? "success" : "neutral"} />
                  </Td>
                  <Td>
                    <button type="button" onClick={() => void toggleStatus(cat)} className={buttonSecondary}>
                      {cat.is_active ? "Hide" : "Activate"}
                    </button>
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-2.5 md:hidden">
          {categories.map((cat) => (
            <div key={cat.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5 space-y-2.5">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="font-display text-sm font-bold text-[var(--color-text)]">{cat.name}</p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{cat.description || "—"}</p>
                </div>
                <StatusPill label={cat.is_active ? "Active" : "Hidden"} tone={cat.is_active ? "success" : "neutral"} />
              </div>
              <div className="flex justify-end border-t border-[var(--color-border)] pt-2">
                <button type="button" onClick={() => void toggleStatus(cat)} className={`${buttonSecondary} !min-h-[38px] !px-3 !text-xs`}>
                  {cat.is_active ? "Hide" : "Activate"}
                </button>
              </div>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
