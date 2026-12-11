import { useEffect, useMemo, useRef, useState, type FormEvent } from "react";
import { ArrowDown, ArrowUp, ImagePlus, Pencil, Plus, Search, Trash2, Users } from "lucide-react";
import api from "@/lib/api";
import { assetUrl } from "@/lib/assetUrl";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import {
  EmptyState, ErrorBanner, LoadingState, Modal, PageHeader, Panel, StatCard, StatusPill,
  TableShell, Td, Th, buttonDanger, buttonPrimary, buttonSecondary, inputClass,
} from "@/components/inventory/InventoryUi";
import type { SeatingAreaRecord } from "@/types/reservations";

interface SeatingAreaStats {
  total: number;
  active: number;
  inactive: number;
}

interface FormState {
  name: string;
  description: string;
  capacity: string;
  display_order: string;
  is_active: boolean;
  is_bookable: boolean;
}

const EMPTY_FORM: FormState = {
  name: "",
  description: "",
  capacity: "",
  display_order: "0",
  is_active: true,
  is_bookable: true,
};

const PAGE_SIZE = 8;

export default function AdminSeatingAreasPage() {
  const confirm = useConfirm();
  const [areas, setAreas] = useState<SeatingAreaRecord[]>([]);
  const [stats, setStats] = useState<SeatingAreaStats>({ total: 0, active: 0, inactive: 0 });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState<"all" | "active" | "inactive">("all");
  const [page, setPage] = useState(1);

  const [editing, setEditing] = useState<SeatingAreaRecord | null>(null);
  const [showForm, setShowForm] = useState(false);
  const [form, setForm] = useState<FormState>(EMPTY_FORM);
  const [formError, setFormError] = useState("");
  const [saving, setSaving] = useState(false);
  const [imageBusy, setImageBusy] = useState(false);
  const [confirmDelete, setConfirmDelete] = useState<SeatingAreaRecord | null>(null);
  const fileInput = useRef<HTMLInputElement | null>(null);

  const load = async () => {
    setLoading(true);
    setError("");
    try {
      const res = await api.get<{ data: SeatingAreaRecord[]; stats?: SeatingAreaStats }>("/admin/seating-areas");
      setAreas(res.data.data || []);
      setStats(res.data.stats ?? { total: (res.data.data || []).length, active: 0, inactive: 0 });
    } catch {
      setError("We could not load seating areas. Please retry.");
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    void load();
  }, []);

  const filtered = useMemo(() => {
    const term = search.trim().toLowerCase();
    return areas.filter((area) => {
      if (statusFilter === "active" && !area.is_active) return false;
      if (statusFilter === "inactive" && area.is_active) return false;
      if (!term) return true;
      return area.name.toLowerCase().includes(term) || (area.description ?? "").toLowerCase().includes(term);
    });
  }, [areas, search, statusFilter]);

  const lastPage = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const visible = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);

  useEffect(() => {
    if (page > lastPage) setPage(lastPage);
  }, [page, lastPage]);

  function openCreate() {
    setEditing(null);
    setForm(EMPTY_FORM);
    setFormError("");
    setShowForm(true);
  }

  function openEdit(area: SeatingAreaRecord) {
    setEditing(area);
    setForm({
      name: area.name,
      description: area.description ?? "",
      capacity: String(area.capacity),
      display_order: String(area.display_order ?? 0),
      is_active: area.is_active,
      is_bookable: area.is_bookable,
    });
    setFormError("");
    setShowForm(true);
  }

  function applySaved(area: SeatingAreaRecord) {
    setAreas((current) => {
      const exists = current.some((row) => row.id === area.id);
      return exists ? current.map((row) => (row.id === area.id ? area : row)) : [...current, area];
    });
    setStats((current) => {
      if (areas.some((row) => row.id === area.id)) {
        const wasActive = areas.find((row) => row.id === area.id)?.is_active;
        if (wasActive === area.is_active) return current;
        return {
          ...current,
          active: current.active + (area.is_active ? 1 : -1),
          inactive: current.inactive + (area.is_active ? -1 : 1),
        };
      }
      return {
        total: current.total + 1,
        active: current.active + (area.is_active ? 1 : 0),
        inactive: current.inactive + (area.is_active ? 0 : 1),
      };
    });
  }

  async function save(event: FormEvent) {
    event.preventDefault();
    setFormError("");
    if (!form.name.trim()) {
      setFormError("A seating-area name is required.");
      return;
    }
    if (!form.capacity || Number(form.capacity) < 1) {
      setFormError("Capacity must be at least 1 guest.");
      return;
    }
    setSaving(true);
    try {
      const payload = {
        name: form.name.trim(),
        description: form.description.trim() || null,
        capacity: Number(form.capacity),
        display_order: Number(form.display_order) || 0,
        is_active: form.is_active,
        is_bookable: form.is_bookable,
      };
      const res = editing
        ? await api.put<{ data: SeatingAreaRecord }>(`/admin/seating-areas/${editing.id}`, payload)
        : await api.post<{ data: SeatingAreaRecord }>("/admin/seating-areas", payload);
      const saved = res.data.data;
      applySaved(saved);
      setEditing(saved);
      setFormError("");
    } catch (err: unknown) {
      const response = (err as { response?: { status?: number; data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
      const firstFieldError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined;
      setFormError(firstFieldError || response?.data?.message || "The seating area could not be saved.");
    } finally {
      setSaving(false);
    }
  }

  async function toggleStatus(area: SeatingAreaRecord) {
    try {
      const res = await api.patch<{ data: SeatingAreaRecord }>(`/admin/seating-areas/${area.id}/status`);
      applySaved(res.data.data);
    } catch {
      setError("The status could not be changed.");
    }
  }

  async function remove(area: SeatingAreaRecord) {
    try {
      await api.delete(`/admin/seating-areas/${area.id}`);
      setAreas((current) => current.filter((row) => row.id !== area.id));
      setStats((current) => ({
        total: Math.max(0, current.total - 1),
        active: Math.max(0, current.active - (area.is_active ? 1 : 0)),
        inactive: Math.max(0, current.inactive - (area.is_active ? 0 : 1)),
      }));
      setConfirmDelete(null);
    } catch (err: unknown) {
      const message = (err as { response?: { data?: { message?: string } } })?.response?.data?.message;
      setError(message || "This seating area could not be removed. Deactivate it instead.");
      setConfirmDelete(null);
    }
  }

  async function uploadImages(files: FileList | null) {
    if (!editing || !files || files.length === 0) return;
    setImageBusy(true);
    setError("");
    try {
      const body = new FormData();
      Array.from(files).slice(0, 8).forEach((file) => body.append("images[]", file));
      const res = await api.post<{ data: SeatingAreaRecord }>(`/admin/seating-areas/${editing.id}/images`, body);
      applySaved(res.data.data);
      setEditing(res.data.data);
    } catch (err: unknown) {
      const response = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
      const firstFieldError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined;
      const msg = firstFieldError || response?.data?.message || "The images could not be uploaded.";
      setFormError(msg);
      setError(msg);
    } finally {
      setImageBusy(false);
      if (fileInput.current) fileInput.current.value = "";
    }
  }

  async function removeImage(imageId: number) {
    if (!editing) return;
    if (!await confirm({
      title: "Remove image?",
      message: "This image will be deleted from the seating area gallery.",
      confirmLabel: "Remove image",
      tone: "danger",
    })) return;
    setImageBusy(true);
    try {
      const res = await api.delete<{ data: SeatingAreaRecord }>(`/admin/seating-areas/${editing.id}/images/${imageId}`);
      applySaved(res.data.data);
      setEditing(res.data.data);
    } catch {
      setFormError("The image could not be removed.");
      setError("The image could not be removed.");
    } finally {
      setImageBusy(false);
    }
  }

  async function reorderImage(imageId: number, direction: -1 | 1) {
    if (!editing) return;
    const ids = editing.images.map((image) => image.id);
    const index = ids.indexOf(imageId);
    const target = index + direction;
    if (index < 0 || target < 0 || target >= ids.length) return;
    [ids[index], ids[target]] = [ids[target], ids[index]];
    setImageBusy(true);
    try {
      const res = await api.patch<{ data: SeatingAreaRecord }>(`/admin/seating-areas/${editing.id}/images/order`, { image_ids: ids });
      applySaved(res.data.data);
      setEditing(res.data.data);
    } catch {
      setFormError("The image order could not be saved.");
      setError("The image order could not be saved.");
    } finally {
      setImageBusy(false);
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Seating Areas"
        subtitle="Dining rooms, outdoor courtyards and private suites guests can reserve."
        actions={
          <button type="button" onClick={openCreate} className={buttonPrimary}>
            <Plus className="h-4 w-4" /> Add Seating Area
          </button>
        }
      />

      <div className="grid grid-cols-3 gap-3">
        <StatCard label="Total Areas" value={stats.total} tone="neutral" />
        <StatCard label="Active" value={stats.active} tone="success" />
        <StatCard label="Inactive" value={stats.inactive} tone="warning" />
      </div>

      {error && <ErrorBanner message={error} />}

      <Panel>
        <div className="mb-4 flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
          <div className="flex flex-wrap gap-2">
            {(["all", "active", "inactive"] as const).map((value) => (
              <button
                key={value}
                type="button"
                onClick={() => { setStatusFilter(value); setPage(1); }}
                className={`rounded-full border px-3.5 py-1.5 text-xs font-bold uppercase tracking-wider ${
                  statusFilter === value
                    ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                    : "border-[var(--color-border)] text-[var(--color-text-secondary)] hover:border-[var(--color-accent)]"
                }`}
              >
                {value}
              </button>
            ))}
          </div>
          <label className="relative block">
            <span className="sr-only">Search seating areas</span>
            <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" />
            <input
              value={search}
              onChange={(e) => { setSearch(e.target.value); setPage(1); }}
              placeholder="Search seating areas"
              className="min-h-[38px] w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] py-1.5 pl-8 pr-3 text-xs font-semibold text-[var(--color-text)] sm:w-56"
            />
          </label>
        </div>

        {loading ? (
          <LoadingState label="Loading seating areas…" />
        ) : filtered.length === 0 ? (
          <EmptyState message={areas.length === 0 ? "No seating areas yet. Add your first one." : "No seating areas match this filter."} />
        ) : (
          <>
            <div className="hidden md:block">
              <TableShell>
                <thead>
                  <tr>
                    <Th>Area</Th>
                    <Th>Description</Th>
                    <Th>Capacity</Th>
                    <Th>Tables</Th>
                    <Th>Status</Th>
                    <Th>Actions</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {visible.map((area) => (
                    <tr key={area.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                      <Td>
                        <div className="flex items-center gap-3">
                          {area.primary_image_url ? (
                            <img src={assetUrl(area.primary_image_url) ?? undefined} alt="" className="h-10 w-10 rounded-lg object-cover" />
                          ) : (
                            <span className="grid h-10 w-10 place-items-center rounded-lg bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]">
                              <ImagePlus size={15} />
                            </span>
                          )}
                          <div>
                            <p className="font-semibold">{area.name}</p>
                            <p className="text-[11px] text-[var(--color-text-secondary)]">{area.images.length} image{area.images.length === 1 ? "" : "s"}</p>
                          </div>
                        </div>
                      </Td>
                      <Td className="max-w-[240px] text-xs text-[var(--color-text-secondary)]">{area.description || "—"}</Td>
                      <Td className="tabular-nums">{area.capacity} guests</Td>
                      <Td className="tabular-nums">{area.tables_count}</Td>
                      <Td>
                        <button type="button" onClick={() => void toggleStatus(area)} aria-label={`Toggle ${area.name} status`}>
                          <StatusPill label={area.is_active ? "Active" : "Inactive"} tone={area.is_active ? "success" : "neutral"} />
                        </button>
                      </Td>
                      <Td>
                        <div className="flex items-center gap-1.5">
                          <button type="button" onClick={() => openEdit(area)} className="rounded-lg border border-[var(--color-border)] p-1.5 text-[var(--color-text)] hover:border-[var(--color-accent)]" aria-label={`Edit ${area.name}`}>
                            <Pencil size={14} />
                          </button>
                          <button type="button" onClick={() => setConfirmDelete(area)} className="rounded-lg border border-[var(--color-border)] p-1.5 text-[var(--color-danger)] hover:border-[var(--color-danger)]" aria-label={`Remove ${area.name}`}>
                            <Trash2 size={14} />
                          </button>
                        </div>
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            </div>

            <div className="space-y-2.5 md:hidden">
              {visible.map((area) => (
                <div key={area.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5">
                  <div className="flex items-start justify-between gap-2">
                    <div className="flex items-center gap-2.5">
                      {area.primary_image_url ? (
                        <img src={assetUrl(area.primary_image_url) ?? undefined} alt="" className="h-12 w-12 rounded-lg object-cover" />
                      ) : (
                        <span className="grid h-12 w-12 place-items-center rounded-lg bg-[var(--color-surface)] text-[var(--color-text-secondary)]">
                          <ImagePlus size={16} />
                        </span>
                      )}
                      <div>
                        <p className="font-display text-sm font-bold text-[var(--color-text)]">{area.name}</p>
                        <p className="mt-0.5 line-clamp-2 text-xs text-[var(--color-text-secondary)]">{area.description || "No description"}</p>
                      </div>
                    </div>
                    <StatusPill label={area.is_active ? "Active" : "Inactive"} tone={area.is_active ? "success" : "neutral"} />
                  </div>
                  <div className="mt-2 flex items-center justify-between">
                    <p className="flex items-center gap-1 text-xs font-semibold tabular-nums text-[var(--color-accent)]">
                      <Users size={12} /> {area.capacity} guests · {area.tables_count} tables
                    </p>
                    <div className="flex gap-1.5">
                      <button type="button" onClick={() => openEdit(area)} className="rounded-lg border border-[var(--color-border)] p-1.5" aria-label={`Edit ${area.name}`}><Pencil size={13} /></button>
                      <button type="button" onClick={() => setConfirmDelete(area)} className="rounded-lg border border-[var(--color-border)] p-1.5 text-[var(--color-danger)]" aria-label={`Remove ${area.name}`}><Trash2 size={13} /></button>
                    </div>
                  </div>
                </div>
              ))}
            </div>

            {lastPage > 1 && (
              <div className="mt-4 flex items-center justify-between gap-3 text-xs">
                <span className="text-[var(--color-text-secondary)]">Page {page} of {lastPage}</span>
                <div className="flex gap-2">
                  <button type="button" className={buttonSecondary} disabled={page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))}>Previous</button>
                  <button type="button" className={buttonSecondary} disabled={page >= lastPage} onClick={() => setPage((current) => current + 1)}>Next</button>
                </div>
              </div>
            )}
          </>
        )}
      </Panel>

      {showForm && (
        <Modal
          title={editing ? `Edit ${editing.name}` : "Add Seating Area"}
          onClose={() => setShowForm(false)}
          wide
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} onClick={() => setShowForm(false)}>Close</button>
              <button type="submit" form="seating-area-form" className={buttonPrimary} disabled={saving}>
                {saving ? "Saving…" : editing ? "Save Changes" : "Create Area"}
              </button>
            </div>
          }
        >
          <form id="seating-area-form" onSubmit={save} className="space-y-4">
            {formError && <ErrorBanner message={formError} />}
            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Name *
                <input className={`${inputClass} mt-1.5`} required value={form.name} onChange={(e) => setForm((current) => ({ ...current, name: e.target.value }))} placeholder="Indoor Dining" />
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Capacity *
                <input className={`${inputClass} mt-1.5`} type="number" min={1} max={2000} required value={form.capacity} onChange={(e) => setForm((current) => ({ ...current, capacity: e.target.value }))} placeholder="12" />
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Display Order
                <input className={`${inputClass} mt-1.5`} type="number" min={0} value={form.display_order} onChange={(e) => setForm((current) => ({ ...current, display_order: e.target.value }))} />
              </label>
              <div className="flex items-end gap-4 pb-1">
                <label className="flex items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                  <input type="checkbox" checked={form.is_active} onChange={(e) => setForm((current) => ({ ...current, is_active: e.target.checked }))} />
                  Active
                </label>
                <label className="flex items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                  <input type="checkbox" checked={form.is_bookable} onChange={(e) => setForm((current) => ({ ...current, is_bookable: e.target.checked }))} />
                  Bookable
                </label>
              </div>
            </div>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Description
              <textarea className={`${inputClass} mt-1.5`} rows={3} value={form.description} onChange={(e) => setForm((current) => ({ ...current, description: e.target.value }))} placeholder="What guests can expect in this area" />
            </label>

            {editing && (
              <div className="space-y-3 rounded-xl border border-[var(--color-border)] p-3.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                  <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Images</p>
                  <button type="button" className={buttonSecondary} onClick={() => fileInput.current?.click()} disabled={imageBusy}>
                    <ImagePlus size={14} /> {imageBusy ? "Working…" : "Upload Images"}
                  </button>
                  <input
                    ref={fileInput}
                    type="file"
                    accept="image/jpeg,image/png,image/webp"
                    multiple
                    className="hidden"
                    onChange={(e) => void uploadImages(e.target.files)}
                  />
                </div>
                <p className="text-[11px] text-[var(--color-text-secondary)]">JPG, PNG or WebP · up to 5 MB each · up to 8 at a time.</p>
                {editing.images.length === 0 ? (
                  <p className="rounded-lg border border-dashed border-[var(--color-border)] p-4 text-center text-xs text-[var(--color-text-secondary)]">No images uploaded yet.</p>
                ) : (
                  <ul className="space-y-2">
                    {editing.images.map((image, index) => (
                      <li key={image.id} className="flex items-center gap-2 rounded-lg border border-[var(--color-border)] p-2">
                        <img src={assetUrl(image.url) ?? undefined} alt="" className="h-12 w-16 rounded object-cover" />
                        <span className="flex-1 text-[11px] text-[var(--color-text-secondary)]">Image {index + 1}</span>
                        <button type="button" onClick={() => void reorderImage(image.id, -1)} disabled={index === 0 || imageBusy} className="rounded border border-[var(--color-border)] p-1 disabled:opacity-40" aria-label="Move image up"><ArrowUp size={12} /></button>
                        <button type="button" onClick={() => void reorderImage(image.id, 1)} disabled={index === editing.images.length - 1 || imageBusy} className="rounded border border-[var(--color-border)] p-1 disabled:opacity-40" aria-label="Move image down"><ArrowDown size={12} /></button>
                        <button type="button" onClick={() => void removeImage(image.id)} disabled={imageBusy} className="rounded border border-[var(--color-border)] p-1 text-[var(--color-danger)]" aria-label="Remove image"><Trash2 size={12} /></button>
                      </li>
                    ))}
                  </ul>
                )}
              </div>
            )}
          </form>
        </Modal>
      )}

      {confirmDelete && (
        <Modal
          title="Remove seating area?"
          onClose={() => setConfirmDelete(null)}
          footer={
            <div className="flex justify-end gap-2">
              <button type="button" className={buttonSecondary} onClick={() => setConfirmDelete(null)}>Keep Area</button>
              <button type="button" className={buttonDanger} onClick={() => void remove(confirmDelete)}>Remove Area</button>
            </div>
          }
        >
          <p className="text-sm text-[var(--color-text)]">
            <strong>{confirmDelete.name}</strong> will be removed. Areas with tables or reservation history are protected and can only be deactivated.
          </p>
        </Modal>
      )}
    </div>
  );
}
