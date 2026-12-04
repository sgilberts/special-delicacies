import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { ImagePlus, Pencil, Plus, RefreshCw, Search, Trash2 } from "lucide-react";
import api from "@/lib/api";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import {
  EmptyState,
  ErrorBanner,
  LoadingState,
  Modal,
  PageHeader,
  Pager,
  Panel,
  StatCard,
  StatusPill,
  TableShell,
  Td,
  Th,
  buttonPrimary,
  buttonSecondary,
  inputClass,
} from "@/components/inventory/InventoryUi";
import type { PageMeta } from "@/lib/inventory";

interface AreaTable {
  id: number;
  table_number: string;
  display_name: string;
  capacity: number;
  is_active: boolean;
}

interface SeatingArea {
  id: number;
  name: string;
  description: string | null;
  image_url: string | null;
  capacity: number;
  is_bookable: boolean;
  is_active: boolean;
  display_order: number;
  tables_count: number;
  tables: AreaTable[];
}

interface VenueSettings {
  name: string;
  description: string;
  capacity: number;
  booking_enabled: boolean;
  image_url: string | null;
}

interface AreaForm {
  id: number | null;
  name: string;
  description: string;
  capacity: number;
  display_order: number;
  is_active: boolean;
  is_bookable: boolean;
  image: File | null;
  imagePreview: string | null;
  removeImage: boolean;
}

const emptyForm: AreaForm = {
  id: null,
  name: "",
  description: "",
  capacity: 0,
  display_order: 0,
  is_active: true,
  is_bookable: true,
  image: null,
  imagePreview: null,
  removeImage: false,
};

const PAGE_SIZE = 8;

export default function AdminSeatingAreasPage() {
  const confirm = useConfirm();
  const [areas, setAreas] = useState<SeatingArea[]>([]);
  const [counts, setCounts] = useState<{ total: number; active: number; inactive: number } | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const [search, setSearch] = useState("");
  const [statusFilter, setStatusFilter] = useState<"all" | "active" | "inactive">("all");
  const [page, setPage] = useState(1);

  const [form, setForm] = useState<AreaForm | null>(null);
  const [saving, setSaving] = useState(false);
  const [formError, setFormError] = useState("");
  const fileInput = useRef<HTMLInputElement>(null);

  const [venue, setVenue] = useState<VenueSettings | null>(null);
  const [venueSaving, setVenueSaving] = useState(false);
  const [venueError, setVenueError] = useState("");
  const [venueImage, setVenueImage] = useState<File | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const res = await api.get<{ data: SeatingArea[]; meta?: { counts?: { total: number; active: number; inactive: number } } }>("/admin/seating-areas");
      setAreas(res.data.data ?? []);
      setCounts(res.data.meta?.counts ?? null);
    } catch {
      setError("Seating areas could not be loaded.");
    } finally {
      setLoading(false);
    }
  }, []);

  const loadVenue = useCallback(async () => {
    try {
      const res = await api.get<{ data: VenueSettings }>("/admin/seating-areas/venue");
      setVenue(res.data.data);
    } catch {
      setVenueError("The whole-venue configuration could not be loaded.");
    }
  }, []);

  useEffect(() => {
    void load();
    void loadVenue();
  }, [load, loadVenue]);

  const filtered = useMemo(() => {
    const term = search.trim().toLowerCase();
    return areas.filter((area) => {
      if (statusFilter === "active" && !area.is_active) return false;
      if (statusFilter === "inactive" && area.is_active) return false;
      if (term === "") return true;
      return area.name.toLowerCase().includes(term) || (area.description ?? "").toLowerCase().includes(term);
    });
  }, [areas, search, statusFilter]);

  const paged = filtered.slice((page - 1) * PAGE_SIZE, page * PAGE_SIZE);
  const meta: PageMeta = {
    current_page: page,
    last_page: Math.max(1, Math.ceil(filtered.length / PAGE_SIZE)),
    per_page: PAGE_SIZE,
    total: filtered.length,
  };

  useEffect(() => {
    if (page > meta.last_page) setPage(meta.last_page);
  }, [page, meta.last_page]);

  function openCreate() {
    setFormError("");
    setForm({ ...emptyForm });
  }

  function openEdit(area: SeatingArea) {
    setFormError("");
    setForm({
      id: area.id,
      name: area.name,
      description: area.description ?? "",
      capacity: area.capacity,
      display_order: area.display_order,
      is_active: area.is_active,
      is_bookable: area.is_bookable,
      image: null,
      imagePreview: area.image_url,
      removeImage: false,
    });
  }

  function chooseImage(file: File | null) {
    if (!form) return;
    setForm({ ...form, image: file, imagePreview: file ? URL.createObjectURL(file) : form.imagePreview, removeImage: false });
  }

  async function save(event: React.FormEvent) {
    event.preventDefault();
    if (!form) return;
    setSaving(true);
    setFormError("");
    try {
      const body = new FormData();
      body.append("name", form.name.trim());
      body.append("description", form.description);
      body.append("capacity", String(form.capacity));
      body.append("display_order", String(form.display_order));
      body.append("is_active", form.is_active ? "1" : "0");
      body.append("is_bookable", form.is_bookable ? "1" : "0");
      if (form.image) body.append("image", form.image);

      if (form.id) {
        // Multipart bodies are not parsed on PUT, so the update is posted with
        // Laravel's method spoofing.
        body.append("_method", "PUT");
        await api.post(`/admin/seating-areas/${form.id}`, body);
        if (form.removeImage && !form.image) {
          await api.delete(`/admin/seating-areas/${form.id}/image`);
        }
      } else {
        await api.post("/admin/seating-areas", body);
      }

      setForm(null);
      await load();
    } catch (requestError) {
      const payload = (requestError as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
      const firstField = payload?.errors ? Object.values(payload.errors)[0]?.[0] : undefined;
      setFormError(firstField ?? payload?.message ?? "The seating area could not be saved.");
    } finally {
      setSaving(false);
    }
  }

  async function toggleStatus(area: SeatingArea) {
    try {
      await api.patch(`/admin/seating-areas/${area.id}/status`);
      await load();
    } catch {
      setError("The status could not be changed.");
    }
  }

  async function remove(area: SeatingArea) {
    const confirmed = await confirm({
      title: `Delete ${area.name}?`,
      message: "Areas with tables or reservation history cannot be deleted — deactivate them instead.",
      confirmLabel: "Delete area",
      tone: "danger",
    });
    if (!confirmed) return;
    try {
      await api.delete(`/admin/seating-areas/${area.id}`);
      await load();
    } catch (requestError) {
      setError(
        (requestError as { response?: { data?: { message?: string } } })?.response?.data?.message ??
          "The seating area could not be deleted.",
      );
    }
  }

  async function saveVenue(event: React.FormEvent) {
    event.preventDefault();
    if (!venue) return;
    setVenueSaving(true);
    setVenueError("");
    try {
      const body = new FormData();
      body.append("venue_name", venue.name);
      body.append("venue_description", venue.description);
      body.append("venue_capacity", String(venue.capacity));
      body.append("venue_booking_enabled", venue.booking_enabled ? "1" : "0");
      if (venueImage) body.append("image", venueImage);
      const res = await api.post<{ data: VenueSettings }>("/admin/seating-areas/venue", body);
      setVenue(res.data.data);
      setVenueImage(null);
    } catch (requestError) {
      const payload = (requestError as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
      const firstField = payload?.errors ? Object.values(payload.errors)[0]?.[0] : undefined;
      setVenueError(firstField ?? payload?.message ?? "The venue configuration could not be saved.");
    } finally {
      setVenueSaving(false);
    }
  }

  return (
    <div className="space-y-6">
      <PageHeader
        title="Seating Areas"
        subtitle="Dining rooms, terraces and private suites customers can book."
        actions={
          <div className="flex gap-2">
            <button type="button" className={buttonSecondary} onClick={() => void load()}>
              <RefreshCw className="h-4 w-4" /> Refresh
            </button>
            <button type="button" className={buttonPrimary} onClick={openCreate}>
              <Plus className="h-4 w-4" /> Add Seating Area
            </button>
          </div>
        }
      />

      <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <StatCard label="Total areas" value={counts?.total ?? areas.length} hint="Every seating area on record" />
        <StatCard label="Active" value={counts?.active ?? areas.filter((area) => area.is_active).length} hint="Bookable by customers" tone="success" />
        <StatCard label="Inactive" value={counts?.inactive ?? areas.filter((area) => !area.is_active).length} hint="Hidden from new reservations" tone="warning" />
      </div>

      {error && <ErrorBanner message={error} />}

      <Panel>
        <div className="flex flex-col gap-3 border-b border-[var(--color-border)] pb-4 sm:flex-row sm:items-center sm:justify-between">
          <label className="relative w-full sm:max-w-xs">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" />
            <input
              value={search}
              onChange={(event) => {
                setSearch(event.target.value);
                setPage(1);
              }}
              placeholder="Search seating areas"
              aria-label="Search seating areas"
              className={`${inputClass} pl-9`}
            />
          </label>
          <div className="flex flex-wrap gap-2">
            {(["all", "active", "inactive"] as const).map((value) => (
              <button
                key={value}
                type="button"
                onClick={() => {
                  setStatusFilter(value);
                  setPage(1);
                }}
                className={`rounded-full border px-3 py-1.5 text-xs font-bold uppercase tracking-wider ${
                  statusFilter === value
                    ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                    : "border-[var(--color-border)] text-[var(--color-text-secondary)]"
                }`}
              >
                {value}
              </button>
            ))}
          </div>
        </div>

        {loading ? (
          <LoadingState label="Loading seating areas…" />
        ) : filtered.length === 0 ? (
          <EmptyState message={areas.length === 0 ? "No seating areas yet. Add the first one to start taking bookings." : "No seating areas match this search."} />
        ) : (
          <>
            <div className="hidden md:block">
              <TableShell>
                <thead>
                  <tr>
                    <Th>Area</Th>
                    <Th>Capacity</Th>
                    <Th>Tables</Th>
                    <Th>Status</Th>
                    <Th>Actions</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {paged.map((area) => (
                    <tr key={area.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                      <Td>
                        <div className="flex items-center gap-3">
                          <span className="grid h-11 w-11 shrink-0 place-items-center overflow-hidden rounded-xl bg-[var(--color-surface-secondary)] text-[10px] text-[var(--color-text-secondary)]">
                            {area.image_url ? <img src={area.image_url} alt="" className="h-full w-full object-cover" /> : "No image"}
                          </span>
                          <span>
                            <span className="block font-semibold text-[var(--color-text)]">{area.name}</span>
                            <span className="line-clamp-1 block max-w-xs text-xs text-[var(--color-text-secondary)]">{area.description || "—"}</span>
                          </span>
                        </div>
                      </Td>
                      <Td className="tabular-nums">{area.capacity > 0 ? `${area.capacity} guests` : "Not set"}</Td>
                      <Td className="tabular-nums">{area.tables_count}</Td>
                      <Td>
                        <StatusPill label={area.is_active ? "Active" : "Inactive"} tone={area.is_active ? "success" : "neutral"} />
                      </Td>
                      <Td>
                        <div className="flex flex-wrap gap-1.5">
                          <button type="button" className={`${buttonSecondary} !min-h-8 !px-2.5 !text-xs`} onClick={() => openEdit(area)}>
                            <Pencil className="h-3.5 w-3.5" /> Edit
                          </button>
                          <button type="button" className={`${buttonSecondary} !min-h-8 !px-2.5 !text-xs`} onClick={() => void toggleStatus(area)}>
                            {area.is_active ? "Deactivate" : "Activate"}
                          </button>
                          <button type="button" className={`${buttonSecondary} !min-h-8 !px-2.5 !text-xs !text-[var(--color-danger)]`} onClick={() => void remove(area)}>
                            <Trash2 className="h-3.5 w-3.5" /> Delete
                          </button>
                        </div>
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            </div>

            <div className="space-y-3 md:hidden">
              {paged.map((area) => (
                <div key={area.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5 space-y-2.5">
                  <div className="flex items-start justify-between gap-2">
                    <div className="flex items-center gap-3">
                      <span className="grid h-12 w-12 shrink-0 place-items-center overflow-hidden rounded-xl bg-[var(--color-surface)] text-[9px] text-[var(--color-text-secondary)]">
                        {area.image_url ? <img src={area.image_url} alt="" className="h-full w-full object-cover" /> : "No image"}
                      </span>
                      <div>
                        <p className="font-display text-sm font-bold text-[var(--color-text)]">{area.name}</p>
                        <p className="text-xs text-[var(--color-text-secondary)]">
                          {area.capacity > 0 ? `${area.capacity} guests` : "Capacity not set"} · {area.tables_count} tables
                        </p>
                      </div>
                    </div>
                    <StatusPill label={area.is_active ? "Active" : "Inactive"} tone={area.is_active ? "success" : "neutral"} />
                  </div>
                  <div className="flex flex-wrap gap-1.5 border-t border-[var(--color-border)] pt-2.5">
                    <button type="button" className={`${buttonSecondary} !min-h-8 !px-2.5 !text-xs`} onClick={() => openEdit(area)}>
                      <Pencil className="h-3.5 w-3.5" /> Edit
                    </button>
                    <button type="button" className={`${buttonSecondary} !min-h-8 !px-2.5 !text-xs`} onClick={() => void toggleStatus(area)}>
                      {area.is_active ? "Deactivate" : "Activate"}
                    </button>
                    <button type="button" className={`${buttonSecondary} !min-h-8 !px-2.5 !text-xs !text-[var(--color-danger)]`} onClick={() => void remove(area)}>
                      <Trash2 className="h-3.5 w-3.5" /> Delete
                    </button>
                  </div>
                </div>
              ))}
            </div>

            <Pager meta={meta} onPage={setPage} />
          </>
        )}
      </Panel>

      {/* Whole-venue configuration */}
      <Panel>
        <form onSubmit={saveVenue} className="space-y-4">
          <div>
            <h2 className="font-display text-base font-extrabold text-[var(--color-text)]">Whole-venue booking</h2>
            <p className="text-xs text-[var(--color-text-secondary)]">
              These values appear on the public reservation page and cap the party size a whole-venue request may ask for.
            </p>
          </div>

          {venueError && <ErrorBanner message={venueError} />}

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Venue name
              <input
                className={`${inputClass} mt-1.5`}
                value={venue?.name ?? ""}
                onChange={(event) => setVenue((current) => (current ? { ...current, name: event.target.value } : current))}
                placeholder="The Garden Pavilion"
              />
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Maximum capacity
              <input
                type="number"
                min={0}
                max={5000}
                className={`${inputClass} mt-1.5`}
                value={venue?.capacity ?? 0}
                onChange={(event) => setVenue((current) => (current ? { ...current, capacity: Number(event.target.value) } : current))}
              />
            </label>
          </div>

          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
            Venue description
            <textarea
              rows={3}
              className={`${inputClass} mt-1.5`}
              value={venue?.description ?? ""}
              onChange={(event) => setVenue((current) => (current ? { ...current, description: event.target.value } : current))}
            />
          </label>

          <div className="flex flex-wrap items-center gap-4">
            <label className="inline-flex items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
              <input
                type="checkbox"
                checked={venue?.booking_enabled ?? true}
                onChange={(event) => setVenue((current) => (current ? { ...current, booking_enabled: event.target.checked } : current))}
              />
              Accept whole-venue requests
            </label>
            <label className={`${buttonSecondary} cursor-pointer`}>
              <ImagePlus className="h-4 w-4" /> {venueImage ? venueImage.name : "Change venue image"}
              <input
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="hidden"
                onChange={(event) => setVenueImage(event.target.files?.[0] ?? null)}
              />
            </label>
            {venue?.image_url && <img src={venue.image_url} alt="Venue" className="h-12 w-20 rounded-lg object-cover" />}
          </div>

          <button type="submit" className={buttonPrimary} disabled={venueSaving}>
            {venueSaving ? "Saving…" : "Save venue configuration"}
          </button>
        </form>
      </Panel>

      {form && (
        <Modal
          title={form.id ? `Edit ${form.name || "seating area"}` : "Add seating area"}
          onClose={() => setForm(null)}
          footer={
            <>
              <button type="button" className={buttonSecondary} onClick={() => setForm(null)}>
                Cancel
              </button>
              <button type="submit" form="seating-area-form" className={buttonPrimary} disabled={saving}>
                {saving ? "Saving…" : "Save seating area"}
              </button>
            </>
          }
        >
          <form id="seating-area-form" onSubmit={save} className="space-y-4">
            {formError && <ErrorBanner message={formError} />}

            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Name *
              <input
                required
                className={`${inputClass} mt-1.5`}
                value={form.name}
                onChange={(event) => setForm({ ...form, name: event.target.value })}
                placeholder="Garden Terrace"
              />
            </label>

            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              Description
              <textarea
                rows={3}
                className={`${inputClass} mt-1.5`}
                value={form.description}
                onChange={(event) => setForm({ ...form, description: event.target.value })}
                placeholder="Shaded terrace overlooking the garden"
              />
            </label>

            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Capacity
                <input
                  type="number"
                  min={0}
                  max={2000}
                  className={`${inputClass} mt-1.5`}
                  value={form.capacity}
                  onChange={(event) => setForm({ ...form, capacity: Number(event.target.value) })}
                />
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Display order
                <input
                  type="number"
                  min={0}
                  max={10000}
                  className={`${inputClass} mt-1.5`}
                  value={form.display_order}
                  onChange={(event) => setForm({ ...form, display_order: Number(event.target.value) })}
                />
              </label>
            </div>

            <div className="flex flex-wrap items-center gap-4 text-sm font-semibold text-[var(--color-text)]">
              <label className="inline-flex items-center gap-2">
                <input type="checkbox" checked={form.is_active} onChange={(event) => setForm({ ...form, is_active: event.target.checked })} />
                Active
              </label>
              <label className="inline-flex items-center gap-2">
                <input type="checkbox" checked={form.is_bookable} onChange={(event) => setForm({ ...form, is_bookable: event.target.checked })} />
                Bookable online
              </label>
            </div>

            <div className="space-y-2">
              <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Image</p>
              {form.imagePreview ? (
                <img src={form.imagePreview} alt="Seating area preview" className="h-32 w-full rounded-xl object-cover" />
              ) : (
                <p className="rounded-xl border border-dashed border-[var(--color-border)] p-4 text-center text-xs text-[var(--color-text-secondary)]">
                  No image yet
                </p>
              )}
              <div className="flex flex-wrap gap-2">
                <button type="button" className={buttonSecondary} onClick={() => fileInput.current?.click()}>
                  <ImagePlus className="h-4 w-4" /> {form.imagePreview ? "Change image" : "Upload image"}
                </button>
                {form.imagePreview && (
                  <button
                    type="button"
                    className={`${buttonSecondary} !text-[var(--color-danger)]`}
                    onClick={() => setForm({ ...form, image: null, imagePreview: null, removeImage: true })}
                  >
                    Remove image
                  </button>
                )}
              </div>
              <input
                ref={fileInput}
                type="file"
                accept="image/jpeg,image/png,image/webp"
                className="hidden"
                onChange={(event) => chooseImage(event.target.files?.[0] ?? null)}
              />
              <p className="text-[11px] text-[var(--color-text-secondary)]">JPEG, PNG or WebP up to 5 MB.</p>
            </div>
          </form>
        </Modal>
      )}
    </div>
  );
}
