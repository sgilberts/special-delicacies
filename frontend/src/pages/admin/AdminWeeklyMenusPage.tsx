import { useCallback, useEffect, useMemo, useState } from "react";
import api from "@/lib/api";
import { useConfirm } from "@/components/ui/ConfirmDialog";

type WeeklyMenuItem = { id: number; name: string; unit_price: string; available_days: number[]; is_enabled: boolean; description: string | null };
type Menu = {
  id: number; reference: string; title: string; week_start: string; week_end: string; status: string;
  visibility: string; order_cutoff_at: string | null; notes: string | null; items: WeeklyMenuItem[];
  organisations: { id: number; name: string }[];
};
type MenuItemOption = { id: number; name: string; price: string; description: string | null; is_available: boolean };
type Options = { categories: { id: number; name: string }[]; menu_items: MenuItemOption[]; organisations: { id: number; name: string; reference: string }[] };
type ItemRow = { menu_item_id: string; name: string; unit_price: string; available_days: number[]; is_enabled: boolean };

const dayLabels = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];
const statusStyles: Record<string, string> = {
  draft: "bg-[var(--color-warning)]/10 text-[var(--color-warning)]",
  published: "bg-[var(--color-success)]/10 text-[var(--color-success)]",
  archived: "bg-[var(--color-text-secondary)]/10 text-[var(--color-text-secondary)]",
};

const emptyItem = (): ItemRow => ({ menu_item_id: "", name: "", unit_price: "", available_days: [1, 2, 3, 4, 5], is_enabled: true });

export default function AdminWeeklyMenusPage() {
  const confirm = useConfirm();
  const [menus, setMenus] = useState<Menu[]>([]);
  const [options, setOptions] = useState<Options>({ categories: [], menu_items: [], organisations: [] });
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [saving, setSaving] = useState(false);

  const [editingId, setEditingId] = useState<number | "new" | null>(null);
  const [title, setTitle] = useState("");
  const [weekStart, setWeekStart] = useState("");
  const [weekEnd, setWeekEnd] = useState("");
  const [visibility, setVisibility] = useState("all_corporate");
  const [organisationIds, setOrganisationIds] = useState<number[]>([]);
  const [cutoff, setCutoff] = useState("");
  const [notes, setNotes] = useState("");
  const [rows, setRows] = useState<ItemRow[]>([emptyItem()]);

  const load = useCallback(async () => {
    try {
      const [menuResponse, optionResponse] = await Promise.all([
        api.get<{ data: Menu[] }>("/admin/weekly-menus", { params: { per_page: 100 } }),
        api.get<{ data: Options }>("/admin/weekly-menus/options"),
      ]);
      setMenus(menuResponse.data.data);
      setOptions(optionResponse.data.data);
    } catch {
      setError("Weekly menus could not be loaded. Check your permissions.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { void load(); }, [load]);

  const editing = useMemo(() => menus.find((menu) => menu.id === editingId) ?? null, [menus, editingId]);

  function startNew() {
    setEditingId("new");
    setTitle("");
    setWeekStart("");
    setWeekEnd("");
    setVisibility("all_corporate");
    setOrganisationIds([]);
    setCutoff("");
    setNotes("");
    setRows([emptyItem()]);
    setError(""); setNotice("");
  }

  function startEdit(menu: Menu) {
    setEditingId(menu.id);
    setTitle(menu.title);
    setWeekStart(menu.week_start);
    setWeekEnd(menu.week_end);
    setVisibility(menu.visibility);
    setOrganisationIds(menu.organisations.map((organisation) => organisation.id));
    setCutoff(menu.order_cutoff_at ? menu.order_cutoff_at.slice(0, 16) : "");
    setNotes(menu.notes ?? "");
    setRows(menu.items.map((item) => ({
      menu_item_id: "", name: item.name, unit_price: item.unit_price, available_days: item.available_days, is_enabled: item.is_enabled,
    })));
    setError(""); setNotice("");
  }

  function updateRow(index: number, patch: Partial<ItemRow>) {
    setRows((current) => current.map((row, position) => position === index ? { ...row, ...patch } : row));
  }

  function selectMenuItem(index: number, menuItemId: string) {
    const option = options.menu_items.find((item) => String(item.id) === menuItemId);
    updateRow(index, {
      menu_item_id: menuItemId,
      name: option?.name ?? "",
      unit_price: option?.price ?? "",
    });
  }

  function toggleDay(index: number, day: number) {
    const row = rows[index];
    const days = row.available_days.includes(day) ? row.available_days.filter((value) => value !== day) : [...row.available_days, day].sort();
    updateRow(index, { available_days: days });
  }

  async function save() {
    setError(""); setNotice("");
    const payload = {
      title: title.trim(),
      week_start: weekStart,
      week_end: weekEnd,
      visibility,
      organisation_ids: visibility === "restricted" ? organisationIds : [],
      order_cutoff_at: cutoff ? cutoff.replace("T", " ") : null,
      notes: notes.trim() || null,
      items: rows.map((row) => ({
        menu_item_id: row.menu_item_id ? Number(row.menu_item_id) : null,
        name: row.name.trim(),
        unit_price: row.unit_price,
        available_days: row.available_days,
        is_enabled: row.is_enabled,
      })),
    };

    setSaving(true);
    try {
      if (editingId === "new") {
        await api.post("/admin/weekly-menus", payload);
        setNotice("Weekly menu created as a draft.");
      } else if (typeof editingId === "number") {
        await api.put(`/admin/weekly-menus/${editingId}`, payload);
        setNotice("Weekly menu updated.");
      }
      setEditingId(null);
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "The weekly menu could not be saved.");
    } finally {
      setSaving(false);
    }
  }

  async function action(menu: Menu, verb: "publish" | "unpublish" | "archive" | "delete") {
    setError(""); setNotice("");
    if (verb === "delete" && !await confirm({
      title: "Delete weekly menu?",
      message: `Delete “${menu.title}”? This permanently removes the draft weekly menu.`,
      confirmLabel: "Delete menu",
      tone: "danger",
    })) return;
    try {
      if (verb === "delete") await api.delete(`/admin/weekly-menus/${menu.id}`);
      else await api.post(`/admin/weekly-menus/${menu.id}/${verb}`);
      setNotice(`Weekly menu ${verb === "delete" ? "deleted" : verb + "ed"}.`);
      await load();
    } catch (exception) {
      const message = (exception as { response?: { data?: { message?: string } } }).response?.data?.message;
      setError(message ?? "This action could not be completed.");
    }
  }

  return (
    <div className="mx-auto max-w-6xl space-y-5 px-4 py-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-[var(--color-text)]">Corporate weekly menus</h1>
          <p className="text-sm text-[var(--color-text-secondary)]">Publish database-driven weekly menus corporate customers can order from.</p>
        </div>
        <button type="button" onClick={startNew} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white">New weekly menu</button>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-4 text-sm text-[var(--color-success)]">{notice}</p>}

      {editingId !== null && (
        <section className="space-y-4 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
          <h2 className="text-lg font-bold text-[var(--color-text)]">{editingId === "new" ? "New weekly menu" : `Edit ${editing?.title ?? ""}`}</h2>
          <div className="grid gap-3 sm:grid-cols-2">
            <label className="text-sm font-semibold text-[var(--color-text)]">Title
              <input value={title} onChange={(event) => setTitle(event.target.value)} maxLength={150} className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} />
            </label>
            <label className="text-sm font-semibold text-[var(--color-text)]">Visibility
              <select value={visibility} onChange={(event) => setVisibility(event.target.value)} className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
                <option value="all_corporate">All corporate customers</option>
                <option value="restricted">Selected organisations only</option>
              </select>
            </label>
            <label className="text-sm font-semibold text-[var(--color-text)]">Week start
              <input type="date" value={weekStart} onChange={(event) => setWeekStart(event.target.value)} className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} />
            </label>
            <label className="text-sm font-semibold text-[var(--color-text)]">Week end
              <input type="date" value={weekEnd} onChange={(event) => setWeekEnd(event.target.value)} className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} />
            </label>
            <label className="text-sm font-semibold text-[var(--color-text)]">Order cutoff (optional)
              <input type="datetime-local" value={cutoff} onChange={(event) => setCutoff(event.target.value)} className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} />
            </label>
            <label className="text-sm font-semibold text-[var(--color-text)]">Notes
              <input value={notes} onChange={(event) => setNotes(event.target.value)} maxLength={2000} className="mt-1 min-h-11 w-full rounded-xl border bg-[var(--color-input-background)] px-3 text-sm" style={{ borderColor: "var(--color-border)" }} />
            </label>
          </div>

          {visibility === "restricted" && (
            <div>
              <p className="text-sm font-semibold text-[var(--color-text)]">Organisations</p>
              <div className="mt-1 flex flex-wrap gap-2">
                {options.organisations.map((organisation) => (
                  <label key={organisation.id} className="flex min-h-11 items-center gap-2 rounded-xl border px-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
                    <input type="checkbox" checked={organisationIds.includes(organisation.id)}
                      onChange={(event) => setOrganisationIds((current) => event.target.checked ? [...current, organisation.id] : current.filter((id) => id !== organisation.id))} />
                    {organisation.name}
                  </label>
                ))}
              </div>
            </div>
          )}

          <div className="space-y-3">
            <div className="flex items-center justify-between">
              <p className="text-sm font-bold text-[var(--color-text)]">Menu items</p>
              <button type="button" onClick={() => setRows((current) => [...current, emptyItem()])} className="min-h-9 rounded-lg border px-3 text-xs font-semibold" style={{ borderColor: "var(--color-border)" }}>Add item</button>
            </div>
            {rows.map((row, index) => (
              <div key={index} className="space-y-2 rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                <div className="grid gap-2 sm:grid-cols-[1fr_1fr_auto_auto]">
                  <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Menu item
                    <select value={row.menu_item_id} onChange={(event) => selectMenuItem(index, event.target.value)} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }}>
                      <option value="">Custom item</option>
                      {options.menu_items.map((item) => <option key={item.id} value={item.id}>{item.name}{item.is_available ? "" : " (unavailable)"}</option>)}
                    </select>
                  </label>
                  <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Name
                    <input value={row.name} onChange={(event) => updateRow(index, { name: event.target.value })} maxLength={150} className="mt-1 min-h-10 w-full rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
                  </label>
                  <label className="text-xs font-semibold text-[var(--color-text-secondary)]">Price
                    <input value={row.unit_price} onChange={(event) => updateRow(index, { unit_price: event.target.value })} inputMode="decimal" className="mt-1 min-h-10 w-24 rounded-lg border bg-[var(--color-input-background)] px-2 text-sm" style={{ borderColor: "var(--color-border)" }} />
                  </label>
                  <div className="flex items-end gap-2">
                    <label className="flex min-h-10 items-center gap-1 text-xs font-semibold text-[var(--color-text-secondary)]">
                      <input type="checkbox" checked={row.is_enabled} onChange={(event) => updateRow(index, { is_enabled: event.target.checked })} /> Enabled
                    </label>
                    <button type="button" onClick={() => setRows((current) => current.filter((_, position) => position !== index))} className="min-h-10 rounded-lg border px-2 text-xs font-semibold text-[var(--color-danger)]" style={{ borderColor: "var(--color-border)" }}>Remove</button>
                  </div>
                </div>
                <div className="flex flex-wrap gap-1">
                  {dayLabels.map((label, position) => {
                    const day = position + 1;
                    return (
                      <button key={day} type="button" onClick={() => toggleDay(index, day)}
                        className={`min-h-9 rounded-lg border px-2 text-xs font-semibold ${row.available_days.includes(day) ? "bg-[var(--color-accent)] text-white" : ""}`}
                        style={{ borderColor: "var(--color-border)" }}>{label}</button>
                    );
                  })}
                </div>
              </div>
            ))}
          </div>

          <div className="flex flex-wrap gap-2">
            <button type="button" onClick={() => void save()} disabled={saving} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-60">{saving ? "Saving…" : "Save draft"}</button>
            <button type="button" onClick={() => setEditingId(null)} className="min-h-11 rounded-xl border px-4 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>Cancel</button>
          </div>
        </section>
      )}

      {loading ? <p className="text-sm text-[var(--color-text-secondary)]">Loading weekly menus…</p> : (
        <div className="space-y-3">
          {menus.length === 0 && <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>No weekly menus yet.</p>}
          {menus.map((menu) => (
            <section key={menu.id} className="space-y-2 rounded-xl border bg-[var(--color-surface)] p-4" style={{ borderColor: "var(--color-border)" }}>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <h2 className="font-bold text-[var(--color-text)]">{menu.title}</h2>
                  <p className="text-xs text-[var(--color-text-secondary)]">{menu.reference} · {menu.week_start} – {menu.week_end} · {menu.items.length} item(s)</p>
                </div>
                <span className={`rounded-full px-3 py-1 text-xs font-bold ${statusStyles[menu.status] ?? ""}`}>{menu.status}</span>
              </div>
              <div className="flex flex-wrap gap-2">
                {menu.status === "draft" && <button type="button" onClick={() => startEdit(menu)} className="min-h-9 rounded-lg border px-3 text-xs font-semibold" style={{ borderColor: "var(--color-border)" }}>Edit</button>}
                {menu.status !== "published" && <button type="button" onClick={() => void action(menu, "publish")} className="min-h-9 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white">Publish</button>}
                {menu.status === "published" && <button type="button" onClick={() => void action(menu, "unpublish")} className="min-h-9 rounded-lg border px-3 text-xs font-semibold" style={{ borderColor: "var(--color-border)" }}>Unpublish</button>}
                {menu.status !== "archived" && <button type="button" onClick={() => void action(menu, "archive")} className="min-h-9 rounded-lg border px-3 text-xs font-semibold" style={{ borderColor: "var(--color-border)" }}>Archive</button>}
                {menu.status === "draft" && <button type="button" onClick={() => void action(menu, "delete")} className="min-h-9 rounded-lg border px-3 text-xs font-semibold text-[var(--color-danger)]" style={{ borderColor: "var(--color-border)" }}>Delete</button>}
              </div>
            </section>
          ))}
        </div>
      )}
    </div>
  );
}
