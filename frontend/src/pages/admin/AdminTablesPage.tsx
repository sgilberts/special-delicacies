import { useEffect, useState, type FormEvent } from "react";
import { AnimatePresence, motion } from "framer-motion";
import { Link } from "react-router-dom";
import { Copy, ExternalLink, Pencil, Plus, QrCode, Trash2, X } from "lucide-react";
import api from "@/lib/api";
import type { QrGenerateResult, RestaurantTable } from "@/types/api";
import { EmptyState, PageHeader, Panel, StatusPill, TableShell, Td, Th, buttonDanger, buttonPrimary, buttonSecondary, inputClass } from "@/components/inventory/InventoryUi";

type SeatingArea = { id: number; name: string; is_active?: boolean };

type QrState = {
  table: RestaurantTable;
  loading: boolean;
  qrUrl: string | null;
  error: string;
  busy: boolean;
};

const emptyForm = { table_number: "", display_name: "", capacity: "4", seating_area_id: "", description: "" };

function apiMessage(error: unknown, fallback: string): string {
  const data = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } }).response?.data;
  return Object.values(data?.errors ?? {})[0]?.[0] || data?.message || fallback;
}

export default function AdminTablesPage() {
  const [tables, setTables] = useState<RestaurantTable[]>([]);
  const [areas, setAreas] = useState<SeatingArea[]>([]);
  const [form, setForm] = useState(emptyForm);
  const [editing, setEditing] = useState<RestaurantTable | null>(null);
  const [editForm, setEditForm] = useState(emptyForm);
  const [deleting, setDeleting] = useState<RestaurantTable | null>(null);
  const [deleteError, setDeleteError] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [qr, setQr] = useState<QrState | null>(null);

  const load = async () => {
    const [tRes, aRes] = await Promise.all([
      api.get<{ data: RestaurantTable[] }>("/admin/tables"),
      api.get<{ data: SeatingArea[] }>("/admin/seating-areas").catch(() => ({ data: { data: [] as SeatingArea[] } })),
    ]);
    setTables(tRes.data.data || []);
    setAreas(aRes.data.data || []);
  };

  useEffect(() => {
    void load().catch(() => setError("We could not load dining tables."));
  }, []);

  const addTable = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    setError("");
    try {
      await api.post("/admin/tables", {
        table_number: form.table_number,
        display_name: form.display_name || null,
        capacity: Number(form.capacity),
        seating_area_id: form.seating_area_id ? Number(form.seating_area_id) : null,
        description: form.description || null,
      });
      setForm(emptyForm);
      await load();
    } catch (err) {
      setError(apiMessage(err, "We could not add this table."));
    } finally {
      setBusy(false);
    }
  };

  const openEdit = (table: RestaurantTable) => {
    setEditing(table);
    setEditForm({
      table_number: table.table_number,
      display_name: table.display_name ?? "",
      capacity: String(table.capacity),
      seating_area_id: table.seating_area_id ? String(table.seating_area_id) : "",
      description: table.description ?? "",
    });
  };

  const saveEdit = async (e: FormEvent) => {
    e.preventDefault();
    if (!editing) return;
    setBusy(true);
    setError("");
    try {
      await api.put(`/admin/tables/${editing.id}`, {
        table_number: editForm.table_number,
        display_name: editForm.display_name || null,
        capacity: Number(editForm.capacity),
        seating_area_id: editForm.seating_area_id ? Number(editForm.seating_area_id) : null,
        description: editForm.description || null,
      });
      setEditing(null);
      await load();
    } catch (err) {
      setError(apiMessage(err, "We could not update this table."));
    } finally {
      setBusy(false);
    }
  };

  const toggleActive = async (table: RestaurantTable) => {
    setError("");
    try {
      await api.patch(`/admin/tables/${table.id}/status`);
      await load();
    } catch (err) {
      setError(apiMessage(err, "We could not change this table's status."));
    }
  };

  const confirmDelete = async () => {
    if (!deleting) return;
    setBusy(true);
    setDeleteError("");
    try {
      await api.delete(`/admin/tables/${deleting.id}`);
      setDeleting(null);
      await load();
    } catch (err) {
      setDeleteError(apiMessage(err, "We could not delete this table."));
    } finally {
      setBusy(false);
    }
  };

  const openQr = async (table: RestaurantTable) => {
    setQr({ table, loading: true, qrUrl: null, error: "", busy: false });
    try {
      const res = await api.get<{ data: { qr_url?: string | null } }>(`/admin/tables/${table.id}/qr`);
      setQr({ table, loading: false, qrUrl: res.data.data?.qr_url ?? null, error: "", busy: false });
    } catch (err) {
      const status = (err as { response?: { status?: number } }).response?.status;
      setQr({
        table,
        loading: false,
        qrUrl: null,
        error: status === 404 ? "This table has no active QR code yet." : "We could not load the QR code.",
        busy: false,
      });
    }
  };

  const generateQr = async () => {
    if (!qr) return;
    setQr({ ...qr, busy: true, error: "" });
    try {
      const res = await api.post<{ data: QrGenerateResult }>(`/admin/tables/${qr.table.id}/qr/generate`);
      setQr({ ...qr, busy: false, qrUrl: res.data.data.qr_url, error: "" });
      await load();
    } catch (err) {
      setQr({ ...qr, busy: false, error: apiMessage(err, "We could not generate a QR code.") });
    }
  };

  const copyLink = async () => {
    if (!qr?.qrUrl) return;
    try {
      await navigator.clipboard.writeText(qr.qrUrl);
      setQr({ ...qr, error: "" });
    } catch {
      setQr({ ...qr, error: "Copy failed. Open the link and copy it from the address bar." });
    }
  };

  const areaName = (table: RestaurantTable) =>
    table.seating_area?.name || areas.find((area) => area.id === table.seating_area_id)?.name || "Unassigned";

  return (
    <div className="space-y-6">
      <PageHeader
        title="Dining Tables"
        subtitle="Floor capacity, availability and the live QR ordering link for each table."
        actions={
          <Link to="/admin/qr-codes" className="btn-accent inline-flex items-center gap-1.5 rounded-xl px-4 py-2 text-sm font-bold no-underline">
            <QrCode className="h-4 w-4" /> QR Code Register
          </Link>
        }
      />

      {error && (
        <div role="alert" className="rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">{error}</div>
      )}

      <Panel>
        <form onSubmit={addTable} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
          <input required value={form.table_number} onChange={(e) => setForm({ ...form, table_number: e.target.value })} placeholder="Table number (e.g. T6)" className={inputClass} />
          <input value={form.display_name} onChange={(e) => setForm({ ...form, display_name: e.target.value })} placeholder="Display name (optional)" className={inputClass} />
          <input required type="number" min="1" max="50" value={form.capacity} onChange={(e) => setForm({ ...form, capacity: e.target.value })} placeholder="Seats" className={inputClass} />
          <select value={form.seating_area_id} onChange={(e) => setForm({ ...form, seating_area_id: e.target.value })} className={inputClass}>
            <option value="">No seating area</option>
            {areas.map((area) => (
              <option key={area.id} value={area.id}>{area.name}</option>
            ))}
          </select>
          <button type="submit" disabled={busy} className={buttonPrimary}>
            <Plus className="h-4 w-4" /> {busy ? "Saving…" : "Add Table"}
          </button>
        </form>
      </Panel>

      <Panel>
        {tables.length === 0 ? (
          <EmptyState message="No dining tables yet. Add the first table above." />
        ) : (
          <>
            <div className="hidden md:block">
              <TableShell>
                <thead>
                  <tr>
                    <Th>Table</Th>
                    <Th>Area</Th>
                    <Th>Capacity</Th>
                    <Th>Status</Th>
                    <Th>QR Ordering</Th>
                    <Th>Actions</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {tables.map((table) => (
                    <tr key={table.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                      <Td>
                        <p className="font-bold text-[var(--color-text)]">{table.table_number}</p>
                        {table.display_name && <p className="text-xs text-[var(--color-text-secondary)]">{table.display_name}</p>}
                      </Td>
                      <Td>{areaName(table)}</Td>
                      <Td className="tabular-nums">{table.capacity} seats</Td>
                      <Td>
                        <StatusPill label={table.is_active ? "Active" : "Inactive"} tone={table.is_active ? "success" : "danger"} />
                      </Td>
                      <Td>
                        <button type="button" onClick={() => void openQr(table)} className={`${buttonSecondary} !min-h-[34px] !px-3 !text-xs`}>
                          <QrCode className="h-3.5 w-3.5" /> {table.has_active_qr ? "View QR" : "Set up QR"}
                        </button>
                      </Td>
                      <Td>
                        <div className="flex flex-wrap gap-2">
                          <button type="button" onClick={() => openEdit(table)} className={`${buttonSecondary} !min-h-[34px] !px-3 !text-xs`}>
                            <Pencil className="h-3.5 w-3.5" /> Edit
                          </button>
                          <button type="button" onClick={() => void toggleActive(table)} className={`${buttonSecondary} !min-h-[34px] !px-3 !text-xs`}>
                            {table.is_active ? "Deactivate" : "Activate"}
                          </button>
                          <button type="button" onClick={() => { setDeleting(table); setDeleteError(""); }} className={`${buttonDanger} !min-h-[34px] !px-3 !text-xs`}>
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
              {tables.map((table) => (
                <div key={table.id} className="space-y-3 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5">
                  <div className="flex items-start justify-between gap-2">
                    <div>
                      <p className="font-display text-sm font-bold text-[var(--color-text)]">Table {table.table_number}</p>
                      <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{areaName(table)} · {table.capacity} seats</p>
                    </div>
                    <StatusPill label={table.is_active ? "Active" : "Inactive"} tone={table.is_active ? "success" : "danger"} />
                  </div>
                  <div className="flex flex-wrap gap-2 border-t border-[var(--color-border)] pt-2.5">
                    <button type="button" onClick={() => void openQr(table)} className={`${buttonSecondary} !min-h-[36px] !px-3 !text-xs`}>
                      <QrCode className="h-3.5 w-3.5" /> QR
                    </button>
                    <button type="button" onClick={() => openEdit(table)} className={`${buttonSecondary} !min-h-[36px] !px-3 !text-xs`}>
                      <Pencil className="h-3.5 w-3.5" /> Edit
                    </button>
                    <button type="button" onClick={() => void toggleActive(table)} className={`${buttonSecondary} !min-h-[36px] !px-3 !text-xs`}>
                      {table.is_active ? "Deactivate" : "Activate"}
                    </button>
                    <button type="button" onClick={() => { setDeleting(table); setDeleteError(""); }} className={`${buttonDanger} !min-h-[36px] !px-3 !text-xs`}>
                      <Trash2 className="h-3.5 w-3.5" /> Delete
                    </button>
                  </div>
                </div>
              ))}
            </div>
          </>
        )}
      </Panel>

      {editing && (
        <div className="fixed inset-0 z-50 flex items-end justify-center bg-black/45 p-0 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-labelledby="edit-table-title">
          <div className="max-h-[92vh] w-full max-w-lg overflow-y-auto rounded-t-3xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xl sm:rounded-2xl">
            <div className="mb-4 flex items-start justify-between gap-3">
              <h2 id="edit-table-title" className="font-display text-lg font-extrabold text-[var(--color-text)]">Edit table {editing.table_number}</h2>
              <button type="button" onClick={() => setEditing(null)} aria-label="Close" className="grid h-9 w-9 place-items-center rounded-xl border border-[var(--color-border)] text-[var(--color-text)]">
                <X className="h-4 w-4" />
              </button>
            </div>
            <form onSubmit={saveEdit} className="space-y-3.5">
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Table number
                <input required value={editForm.table_number} onChange={(e) => setEditForm({ ...editForm, table_number: e.target.value })} className={`${inputClass} mt-1.5`} />
              </label>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Display name
                <input value={editForm.display_name} onChange={(e) => setEditForm({ ...editForm, display_name: e.target.value })} className={`${inputClass} mt-1.5`} />
              </label>
              <div className="grid gap-3 sm:grid-cols-2">
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Seats
                  <input required type="number" min="1" max="50" value={editForm.capacity} onChange={(e) => setEditForm({ ...editForm, capacity: e.target.value })} className={`${inputClass} mt-1.5`} />
                </label>
                <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Seating area
                  <select value={editForm.seating_area_id} onChange={(e) => setEditForm({ ...editForm, seating_area_id: e.target.value })} className={`${inputClass} mt-1.5`}>
                    <option value="">No seating area</option>
                    {areas.map((area) => (
                      <option key={area.id} value={area.id}>{area.name}</option>
                    ))}
                  </select>
                </label>
              </div>
              <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Description
                <textarea rows={2} value={editForm.description} onChange={(e) => setEditForm({ ...editForm, description: e.target.value })} className={`${inputClass} mt-1.5`} />
              </label>
              <div className="flex justify-end gap-2 pt-1">
                <button type="button" onClick={() => setEditing(null)} className={buttonSecondary}>Cancel</button>
                <button type="submit" disabled={busy} className={buttonPrimary}>{busy ? "Saving…" : "Save table"}</button>
              </div>
            </form>
          </div>
        </div>
      )}

      <AnimatePresence>
        {deleting && (
          <motion.div
            className="fixed inset-0 z-50 flex items-center justify-center bg-black/45 p-4"
            role="dialog"
            aria-modal="true"
            aria-labelledby="delete-table-title"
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
            <h2 id="delete-table-title" className="font-display text-lg font-extrabold text-[var(--color-text)]">Delete table {deleting.table_number}?</h2>
            <p className="mt-2 text-sm text-[var(--color-text-secondary)]">
              A table with orders, QR history or reservation allocations cannot be deleted. The server will explain why; deactivate it instead so history stays intact.
            </p>
            {deleteError && (
              <p role="alert" className="mt-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm text-rose-700 dark:text-rose-300">{deleteError}</p>
            )}
            <div className="mt-5 flex justify-end gap-2">
              <button type="button" onClick={() => setDeleting(null)} className={buttonSecondary}>Cancel</button>
              <button type="button" onClick={() => void confirmDelete()} disabled={busy} className={buttonDanger}>{busy ? "Deleting…" : "Delete table"}</button>
            </div>
            </motion.div>
          </motion.div>
        )}
      </AnimatePresence>

      {qr && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/45 p-4" role="dialog" aria-modal="true" aria-labelledby="table-qr-title">
          <div className="w-full max-w-md rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-xl">
            <div className="mb-4 flex items-start justify-between gap-3">
              <div>
                <h2 id="table-qr-title" className="font-display text-lg font-extrabold text-[var(--color-text)]">Table {qr.table.table_number} QR</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">Guests scan this to open the dine-in ordering page for this table.</p>
              </div>
              <button type="button" onClick={() => setQr(null)} aria-label="Close" className="grid h-9 w-9 place-items-center rounded-xl border border-[var(--color-border)] text-[var(--color-text)]">
                <X className="h-4 w-4" />
              </button>
            </div>

            {qr.loading ? (
              <p className="py-8 text-center text-sm text-[var(--color-text-secondary)]">Loading QR code…</p>
            ) : qr.qrUrl ? (
              <div className="space-y-4">
                <div className="flex justify-center">
                  <img
                    src={`https://api.qrserver.com/v1/create-qr-code/?size=240x240&data=${encodeURIComponent(qr.qrUrl)}`}
                    alt={`QR code for table ${qr.table.table_number}`}
                    className="h-56 w-56 rounded-xl border border-[var(--color-border)] bg-white p-2"
                  />
                </div>
                <p className="break-all rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3 font-mono text-[11px] text-[var(--color-text-secondary)]">{qr.qrUrl}</p>
                <div className="flex flex-wrap gap-2">
                  <a href={qr.qrUrl} target="_blank" rel="noreferrer noopener" className={buttonPrimary}>
                    <ExternalLink className="h-4 w-4" /> Open landing
                  </a>
                  <button type="button" onClick={() => void copyLink()} className={buttonSecondary}>
                    <Copy className="h-4 w-4" /> Copy link
                  </button>
                  <a
                    href={`https://api.qrserver.com/v1/create-qr-code/?size=600x600&format=png&data=${encodeURIComponent(qr.qrUrl)}`}
                    target="_blank"
                    rel="noreferrer noopener"
                    className={buttonSecondary}
                  >
                    Download QR
                  </a>
                  <button type="button" onClick={() => void generateQr()} disabled={qr.busy} className={buttonSecondary}>
                    {qr.busy ? "Regenerating…" : "Regenerate"}
                  </button>
                </div>
              </div>
            ) : (
              <div className="space-y-4">
                <p className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-200">
                  {qr.error || "This table has no active QR code yet."}
                </p>
                <p className="text-sm text-[var(--color-text-secondary)]">
                  Generate a secure 64-character token. The raw token is shown only now and is never stored in the database.
                </p>
                <button type="button" onClick={() => void generateQr()} disabled={qr.busy} className={buttonPrimary}>
                  <QrCode className="h-4 w-4" /> {qr.busy ? "Generating…" : "Generate QR code"}
                </button>
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
