import { useCallback, useEffect, useState } from "react";
import { Loader2, MapPin, Plus, Power, Trash2 } from "lucide-react";
import api from "@/lib/api";
import { useToast } from "@/components/ui/useToast";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import type { SeatingAreaRecord } from "@/types/reservations";

type AreaForm = { name: string; description: string; capacity: number; is_bookable: boolean; is_active: boolean; display_order: number };

const emptyForm: AreaForm = { name: "", description: "", capacity: 0, is_bookable: true, is_active: true, display_order: 0 };

export default function AdminSeatingAreasPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const canManage = hasAnyPermission(user?.permissions ?? [], ["reservations.resources.manage"], user?.roles);

  const [areas, setAreas] = useState<SeatingAreaRecord[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [editing, setEditing] = useState<SeatingAreaRecord | null>(null);
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState<AreaForm>(emptyForm);
  const [saving, setSaving] = useState(false);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const { data } = await api.get<{ data: SeatingAreaRecord[] }>("/admin/seating-areas");
      setAreas(data.data);
      setError("");
    } catch {
      setError("We could not load seating areas.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    document.title = "Seating areas | Special Delicacies Admin";
    void load();
  }, [load]);

  const openCreate = () => {
    setEditing(null);
    setForm(emptyForm);
    setShowForm(true);
  };

  const openEdit = (area: SeatingAreaRecord) => {
    setEditing(area);
    setForm({
      name: area.name,
      description: area.description ?? "",
      capacity: area.capacity,
      is_bookable: area.is_bookable,
      is_active: area.is_active,
      display_order: area.display_order,
    });
    setShowForm(true);
  };

  const save = async (event: React.FormEvent) => {
    event.preventDefault();
    setSaving(true);
    try {
      const payload = { ...form, description: form.description || null };
      if (editing) {
        await api.put(`/admin/seating-areas/${editing.id}`, payload);
        success("Seating area updated.");
      } else {
        await api.post("/admin/seating-areas", payload);
        success("Seating area created.");
      }
      setShowForm(false);
      await load();
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      toastError(e?.response?.data?.message || "The seating area could not be saved.");
    } finally {
      setSaving(false);
    }
  };

  const toggle = async (area: SeatingAreaRecord) => {
    try {
      await api.patch(`/admin/seating-areas/${area.id}/status`);
      await load();
    } catch {
      toastError("The status could not be changed.");
    }
  };

  const remove = async (area: SeatingAreaRecord) => {
    if (!window.confirm(`Delete seating area "${area.name}"?`)) return;
    try {
      await api.delete(`/admin/seating-areas/${area.id}`);
      success("Seating area deleted.");
      await load();
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      toastError(e?.response?.data?.message || "The seating area could not be deleted.");
    }
  };

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-[var(--color-text)]">Seating areas</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Configure the restaurant's bookable areas and their tables.</p>
        </div>
        {canManage && (
          <button type="button" onClick={openCreate} className="inline-flex min-h-11 items-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white">
            <Plus className="h-4 w-4" aria-hidden="true" /> New seating area
          </button>
        )}
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 className="h-4 w-4 animate-spin" /> Loading…</p>}

      {showForm && canManage && (
        <form onSubmit={save} className="space-y-4 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
          <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{editing ? `Edit ${editing.name}` : "New seating area"}</h2>
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-sm font-semibold text-[var(--color-text)]">
              <span className="mb-1 block">Name</span>
              <input required value={form.name} onChange={(event) => setForm({ ...form, name: event.target.value })} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
            </label>
            <label className="text-sm font-semibold text-[var(--color-text)]">
              <span className="mb-1 block">Capacity (0 = unconstrained)</span>
              <input type="number" min={0} value={form.capacity} onChange={(event) => setForm({ ...form, capacity: Number(event.target.value) })} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
            </label>
            <label className="text-sm font-semibold text-[var(--color-text)] sm:col-span-2">
              <span className="mb-1 block">Description</span>
              <textarea rows={2} value={form.description} onChange={(event) => setForm({ ...form, description: event.target.value })} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
            </label>
            <label className="text-sm font-semibold text-[var(--color-text)]">
              <span className="mb-1 block">Display order</span>
              <input type="number" min={0} value={form.display_order} onChange={(event) => setForm({ ...form, display_order: Number(event.target.value) })} className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2.5 text-sm" />
            </label>
            <div className="flex flex-wrap items-center gap-4 pt-5">
              <label className="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" checked={form.is_bookable} onChange={(event) => setForm({ ...form, is_bookable: event.target.checked })} /> Bookable</label>
              <label className="flex items-center gap-2 text-sm font-semibold"><input type="checkbox" checked={form.is_active} onChange={(event) => setForm({ ...form, is_active: event.target.checked })} /> Active</label>
            </div>
          </div>
          <div className="flex gap-2">
            <button type="submit" disabled={saving} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-60">{saving ? "Saving…" : "Save"}</button>
            <button type="button" onClick={() => setShowForm(false)} className="min-h-11 rounded-xl border border-[var(--color-border)] px-4 text-sm font-semibold">Cancel</button>
          </div>
        </form>
      )}

      <div className="grid gap-3 md:grid-cols-2">
        {areas.map((area) => (
          <article key={area.id} className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <div className="flex items-start justify-between gap-3">
              <div>
                <h2 className="flex items-center gap-2 font-bold text-[var(--color-text)]"><MapPin className="h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" />{area.name}</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">{area.capacity > 0 ? `Up to ${area.capacity} guests · ` : ""}{area.tables_count} tables</p>
              </div>
              <span className={`rounded-full px-2 py-1 text-[11px] font-bold ${area.is_active && area.is_bookable ? "text-[var(--color-success)]" : "text-[var(--color-danger)]"}`}>
                {area.is_active ? (area.is_bookable ? "Bookable" : "Not bookable") : "Inactive"}
              </span>
            </div>
            {area.description && <p className="mt-2 text-sm text-[var(--color-text-secondary)]">{area.description}</p>}
            {area.tables.length > 0 && (
              <p className="mt-2 text-xs text-[var(--color-text-secondary)]">Tables: {area.tables.map((table) => table.table_number).join(", ")}</p>
            )}
            {canManage && (
              <div className="mt-3 flex flex-wrap gap-2">
                <button type="button" onClick={() => openEdit(area)} className="min-h-9 rounded-lg border border-[var(--color-border)] px-3 text-xs font-semibold">Edit</button>
                <button type="button" onClick={() => toggle(area)} className="inline-flex min-h-9 items-center gap-1 rounded-lg border border-[var(--color-border)] px-3 text-xs font-semibold"><Power className="h-3.5 w-3.5" /> {area.is_active ? "Deactivate" : "Activate"}</button>
                <button type="button" onClick={() => remove(area)} className="inline-flex min-h-9 items-center gap-1 rounded-lg border border-[var(--color-border)] px-3 text-xs font-semibold text-[var(--color-danger)]"><Trash2 className="h-3.5 w-3.5" /> Delete</button>
              </div>
            )}
          </article>
        ))}
        {!loading && areas.length === 0 && (
          <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)] md:col-span-2" style={{ borderColor: "var(--color-border)" }}>
            No seating areas yet. Create one to start taking area and whole-venue bookings.
          </p>
        )}
      </div>
    </div>
  );
}
