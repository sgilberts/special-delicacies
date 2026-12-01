import { useCallback, useEffect, useMemo, useState } from "react";
import { CalendarDays, CheckCircle2, Loader2, Search, XCircle } from "lucide-react";
import api from "@/lib/api";
import { useToast } from "@/components/ui/useToast";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import type { AdminReservationCategory, AdminReservationSettings, ReservationRecord } from "@/types/reservations";

type Tab = "list" | "calendar" | "settings";

type CalendarEntry = {
  id: number;
  reference: string;
  status: string;
  resource_mode: string;
  party_size: number;
  starts_at: string;
  ends_at: string;
  hold_expires_at: string | null;
  contact_name: string;
  is_multi_day: boolean;
  tables: string[];
  seating_area: string | null;
  blocks_venue: boolean;
};

const statusOptions = ["pending", "awaiting_payment", "confirmed", "completed", "declined", "cancelled", "expired"];

function money(value: string | undefined, currency = "GHS"): string {
  if (value === undefined) return "—";
  return `${currency === "GHS" ? "GH₵" : currency} ${Number(value).toFixed(2)}`;
}

function when(value: string): string {
  return new Date(value).toLocaleString("en-GB", { day: "2-digit", month: "short", hour: "2-digit", minute: "2-digit" });
}

export default function AdminReservationsPage() {
  const { user } = useAuth();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];
  const roles = user?.roles;
  const canApprove = hasAnyPermission(permissions, ["reservations.approve"], roles);
  const canCancel = hasAnyPermission(permissions, ["reservations.cancel"], roles);
  const canManage = hasAnyPermission(permissions, ["reservations.manage"], roles);
  const canFinance = hasAnyPermission(permissions, ["reservations.deposits.manage"], roles);

  const [tab, setTab] = useState<Tab>("list");
  const [reservations, setReservations] = useState<ReservationRecord[]>([]);
  const [stats, setStats] = useState<Record<string, number>>({});
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [date, setDate] = useState("");
  const [status, setStatus] = useState("");
  const [search, setSearch] = useState("");
  const [selected, setSelected] = useState<ReservationRecord | null>(null);
  const [busy, setBusy] = useState(false);

  const [depositForm, setDepositForm] = useState({ deposit_percentage: "", reason: "" });
  const [priceForm, setPriceForm] = useState({ price_total: "", reason: "" });
  const [notes, setNotes] = useState("");
  const [tableIds, setTableIds] = useState<number[]>([]);
  const [tables, setTables] = useState<Array<{ id: number; table_number: string; display_name: string | null; capacity: number; is_active: boolean; booking_eligible: boolean }>>([]);

  const [calendar, setCalendar] = useState<CalendarEntry[]>([]);
  const [calendarFrom, setCalendarFrom] = useState(new Date().toISOString().slice(0, 10));
  const [calendarTo, setCalendarTo] = useState(new Date(Date.now() + 6 * 86400000).toISOString().slice(0, 10));

  const [settings, setSettings] = useState<AdminReservationSettings | null>(null);
  const [categories, setCategories] = useState<AdminReservationCategory[]>([]);
  const [settingsDraft, setSettingsDraft] = useState<Record<string, number>>({});

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const params: Record<string, string | number> = { per_page: 50 };
      if (date) params.date = date;
      if (status) params.status = status;
      if (search) params.search = search;
      const { data } = await api.get<{ data: ReservationRecord[]; stats: Record<string, number> }>("/admin/reservations", { params });
      setReservations(data.data);
      setStats(data.stats ?? {});
      setError("");
    } catch {
      setError("We could not load reservations.");
    } finally {
      setLoading(false);
    }
  }, [date, search, status]);

  useEffect(() => {
    document.title = "Reservations | Special Delicacies Admin";
    void load();
  }, [load]);

  const openDetail = async (id: number) => {
    try {
      const { data } = await api.get<{ data: ReservationRecord }>(`/admin/reservations/${id}`);
      setSelected(data.data);
      setNotes(data.data.internal_notes ?? "");
      setDepositForm({ deposit_percentage: data.data.financials?.deposit_percentage ?? "", reason: "" });
      setPriceForm({ price_total: data.data.financials?.price_total ?? "", reason: "" });
      setTableIds(data.data.tables.map((table) => table.id).filter((value): value is number => value !== null));
      if (data.data.resource_mode === "table" && tables.length === 0) {
        try {
          const response = await api.get<{ data: Array<{ id: number; table_number: string; display_name: string | null; capacity: number; is_active: boolean; booking_eligible: boolean }> }>("/admin/tables", { params: { per_page: 100 } });
          setTables(response.data.data);
        } catch {
          setTables([]);
        }
      }
    } catch {
      toastError("The reservation could not be loaded.");
    }
  };

  const action = async (path: string, body: Record<string, unknown> = {}) => {
    if (!selected) return;
    setBusy(true);
    try {
      const { data } = await api.post<{ data: ReservationRecord }>(`/admin/reservations/${selected.id}/${path}`, body);
      setSelected(data.data);
      success("Reservation updated.");
      await load();
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      toastError(e?.response?.data?.message || "That action could not be completed.");
    } finally {
      setBusy(false);
    }
  };

  const saveDeposit = async () => {
    if (!selected) return;
    setBusy(true);
    try {
      const { data } = await api.put<{ data: ReservationRecord }>(`/admin/reservations/${selected.id}/deposit`, {
        deposit_percentage: Number(depositForm.deposit_percentage),
        reason: depositForm.reason || null,
      });
      setSelected(data.data);
      success("Deposit updated.");
      await load();
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      toastError(e?.response?.data?.message || "The deposit could not be updated.");
    } finally {
      setBusy(false);
    }
  };

  const savePrice = async () => {
    if (!selected) return;
    setBusy(true);
    try {
      const { data } = await api.put<{ data: ReservationRecord }>(`/admin/reservations/${selected.id}/price`, {
        price_total: priceForm.price_total,
        reason: priceForm.reason || null,
      });
      setSelected(data.data);
      success("Price updated.");
      await load();
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      toastError(e?.response?.data?.message || "The price could not be updated.");
    } finally {
      setBusy(false);
    }
  };

  const saveTables = async () => {
    if (!selected) return;
    setBusy(true);
    try {
      const { data } = await api.put<{ data: ReservationRecord }>(`/admin/reservations/${selected.id}/tables`, { table_ids: tableIds });
      setSelected(data.data);
      success("Tables reallocated.");
      await load();
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      toastError(e?.response?.data?.message || "The tables could not be reallocated.");
    } finally {
      setBusy(false);
    }
  };

  const saveNotes = async () => {
    if (!selected) return;
    setBusy(true);
    try {
      await api.patch(`/admin/reservations/${selected.id}/notes`, { internal_notes: notes || null });
      success("Notes saved.");
    } catch {
      toastError("The notes could not be saved.");
    } finally {
      setBusy(false);
    }
  };

  const loadCalendar = useCallback(async () => {
    try {
      const { data } = await api.get<{ data: { reservations: CalendarEntry[] } }>("/admin/reservations/calendar", { params: { from: calendarFrom, to: calendarTo } });
      setCalendar(data.data.reservations);
    } catch {
      setCalendar([]);
    }
  }, [calendarFrom, calendarTo]);

  const loadSettings = useCallback(async () => {
    try {
      const [settingsResponse, categoriesResponse] = await Promise.all([
        api.get<{ data: AdminReservationSettings }>("/admin/reservations/settings"),
        api.get<{ data: AdminReservationCategory[] }>("/admin/reservation-categories"),
      ]);
      setSettings(settingsResponse.data.data);
      setSettingsDraft(settingsResponse.data.data.values);
      setCategories(categoriesResponse.data.data);
    } catch {
      console.error("Reservation settings could not be loaded.");
    }
  }, []);

  useEffect(() => {
    if (tab === "calendar") void loadCalendar();
    if (tab === "settings") void loadSettings();
  }, [tab, loadCalendar, loadSettings]);

  const saveSettings = async () => {
    setBusy(true);
    try {
      await api.put("/admin/reservations/settings", settingsDraft);
      success("Reservation policy updated.");
      await loadSettings();
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      toastError(e?.response?.data?.message || "The settings could not be saved.");
    } finally {
      setBusy(false);
    }
  };

  const saveCategory = async (category: AdminReservationCategory) => {
    setBusy(true);
    try {
      await api.put(`/admin/reservation-categories/${category.id}`, {
        deposit_percentage: Number(category.deposit_percentage),
        price_per_guest: category.price_per_guest,
        pricing_mode: category.pricing_mode,
        requires_approval: category.requires_approval,
      });
      success("Category default updated. Existing reservations keep their snapshot.");
      await loadSettings();
    } catch (err: unknown) {
      const e = err as { response?: { data?: { message?: string } } };
      toastError(e?.response?.data?.message || "The category could not be updated.");
    } finally {
      setBusy(false);
    }
  };

  const groupedCalendar = useMemo(() => {
    const groups = new Map<string, CalendarEntry[]>();
    calendar.forEach((entry) => {
      const key = new Date(entry.starts_at).toISOString().slice(0, 10);
      groups.set(key, [...(groups.get(key) ?? []), entry]);
    });
    return Array.from(groups.entries()).sort(([a], [b]) => a.localeCompare(b));
  }, [calendar]);

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-2xl font-bold text-[var(--color-text)]">Reservations</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Review requests, confirm bookings, manage holds and venue exclusivity.</p>
        </div>
        <div className="flex gap-2">
          {(["list", "calendar", "settings"] as Tab[]).map((value) => (
            <button key={value} type="button" onClick={() => setTab(value)} aria-pressed={tab === value}
              className={`min-h-10 rounded-xl border px-4 text-sm font-semibold capitalize ${tab === value ? "border-[var(--color-accent)] bg-[var(--color-accent)]/10 text-[var(--color-accent)]" : "border-[var(--color-border)] text-[var(--color-text-secondary)]"}`}>
              {value}
            </button>
          ))}
        </div>
      </div>

      {tab === "list" && (
        <>
          <div className="grid gap-2 sm:grid-cols-3 lg:grid-cols-6">
            {[
              ["Today", stats.today], ["Pending", stats.pending], ["Awaiting deposit", stats.awaiting_payment],
              ["Confirmed", stats.confirmed], ["Venue bookings", stats.venue_bookings], ["Holds expiring", stats.holds_expiring],
            ].map(([label, value]) => (
              <div key={String(label)} className="rounded-xl border bg-[var(--color-surface)] p-3" style={{ borderColor: "var(--color-border)" }}>
                <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">{label}</p>
                <p className="text-xl font-extrabold text-[var(--color-text)]">{Number(value ?? 0)}</p>
              </div>
            ))}
          </div>

          <div className="flex flex-wrap gap-2">
            <label className="text-sm">
              <span className="sr-only">Date</span>
              <input type="date" value={date} onChange={(event) => setDate(event.target.value)} className="min-h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 text-sm" />
            </label>
            <label className="text-sm">
              <span className="sr-only">Status</span>
              <select value={status} onChange={(event) => setStatus(event.target.value)} className="min-h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 text-sm">
                <option value="">All statuses</option>
                {statusOptions.map((value) => <option key={value} value={value}>{value.replace("_", " ")}</option>)}
              </select>
            </label>
            <label className="relative text-sm">
              <span className="sr-only">Search</span>
              <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
              <input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Reference, name or phone" className="min-h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] pl-9 pr-3 text-sm" />
            </label>
            <button type="button" onClick={() => void load()} className="min-h-10 rounded-xl border border-[var(--color-border)] px-4 text-sm font-semibold">Refresh</button>
          </div>

          {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
          {loading && <p className="flex items-center gap-2 text-sm text-[var(--color-text-secondary)]"><Loader2 className="h-4 w-4 animate-spin" /> Loading…</p>}

          <div className="overflow-x-auto rounded-2xl border bg-[var(--color-surface)]" style={{ borderColor: "var(--color-border)" }}>
            <table className="w-full text-sm">
              <thead className="border-b bg-[var(--color-surface-secondary)]/40 text-left text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>
                <tr>
                  {["Reference", "Guest", "When", "Party", "Allocation", "Status", "Payment"].map((heading) => <th key={heading} className="px-3 py-2">{heading}</th>)}
                </tr>
              </thead>
              <tbody className="divide-y" style={{ borderColor: "var(--color-border)" }}>
                {reservations.map((reservation) => (
                  <tr key={reservation.id} className="cursor-pointer hover:bg-[var(--color-surface-secondary)]/40" onClick={() => void openDetail(reservation.id)}>
                    <td className="px-3 py-2 font-semibold">{reservation.reference}</td>
                    <td className="px-3 py-2">{reservation.contact.name}<span className="block text-xs text-[var(--color-text-secondary)]">{reservation.contact.phone}</span></td>
                    <td className="px-3 py-2">{when(reservation.starts_at)}</td>
                    <td className="px-3 py-2">{reservation.party_size}</td>
                    <td className="px-3 py-2">{reservation.resource_mode === "venue" ? "Whole venue" : reservation.seating_area?.name || reservation.tables.map((table) => table.display_name).join(", ")}</td>
                    <td className="px-3 py-2 font-semibold">{reservation.status_label}</td>
                    <td className="px-3 py-2 text-xs">{reservation.financials ? money(reservation.financials.deposit_required) : "—"}<span className="block text-[var(--color-text-secondary)]">{reservation.payment_status_label}</span></td>
                  </tr>
                ))}
                {!loading && reservations.length === 0 && <tr><td colSpan={7} className="px-3 py-6 text-center text-sm text-[var(--color-text-secondary)]">No reservations match these filters.</td></tr>}
              </tbody>
            </table>
          </div>
        </>
      )}

      {tab === "calendar" && (
        <section className="space-y-4">
          <div className="flex flex-wrap items-end gap-2">
            <label className="text-sm font-semibold">From<input type="date" value={calendarFrom} onChange={(event) => setCalendarFrom(event.target.value)} className="ml-2 min-h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 text-sm" /></label>
            <label className="text-sm font-semibold">To<input type="date" value={calendarTo} onChange={(event) => setCalendarTo(event.target.value)} className="ml-2 min-h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 text-sm" /></label>
            <button type="button" onClick={() => void loadCalendar()} className="min-h-10 rounded-xl border border-[var(--color-border)] px-4 text-sm font-semibold">Load</button>
          </div>
          <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
            {groupedCalendar.map(([day, entries]) => (
              <div key={day} className="rounded-2xl border bg-[var(--color-surface)] p-4" style={{ borderColor: "var(--color-border)" }}>
                <h2 className="flex items-center gap-2 text-sm font-bold text-[var(--color-text)]"><CalendarDays className="h-4 w-4 text-[var(--color-accent)]" aria-hidden="true" />{new Date(day).toLocaleDateString("en-GB", { weekday: "long", day: "2-digit", month: "short" })}</h2>
                <ul className="mt-2 space-y-2">
                  {entries.map((entry) => (
                    <li key={entry.id}>
                      <button type="button" onClick={() => void openDetail(entry.id)} className="w-full rounded-xl border p-2 text-left text-xs hover:border-[var(--color-accent)]" style={{ borderColor: "var(--color-border)" }}>
                        <span className="font-bold text-[var(--color-text)]">{new Date(entry.starts_at).toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit" })} · {entry.reference}</span>
                        <span className="ml-2 rounded-full px-2 py-0.5 font-semibold" style={{ color: entry.blocks_venue ? "var(--color-danger)" : "var(--color-text-secondary)" }}>{entry.status.replace("_", " ")}</span>
                        <span className="mt-0.5 block text-[var(--color-text-secondary)]">{entry.blocks_venue ? "Exclusive whole venue" : entry.seating_area || entry.tables.join(", ")} · {entry.party_size} guests{entry.hold_expires_at ? ` · hold until ${new Date(entry.hold_expires_at).toLocaleTimeString("en-GB", { hour: "2-digit", minute: "2-digit" })}` : ""}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              </div>
            ))}
            {groupedCalendar.length === 0 && <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>No reservations in this range.</p>}
          </div>
        </section>
      )}

      {tab === "settings" && (
        <section className="space-y-5">
          {settings && (
            <div className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
              <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Reservation policy</h2>
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">These provisional defaults are owner-configurable. Deposits are never hardcoded in application logic.</p>
              <div className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {Object.entries(settingsDraft).map(([key, value]) => (
                  <label key={key} className="text-sm font-semibold text-[var(--color-text)]">
                    <span className="mb-1 block text-xs capitalize">{key.replace(/^reservation_/, "").replace(/_/g, " ")}</span>
                    <input type="number" min={0} value={value} onChange={(event) => setSettingsDraft({ ...settingsDraft, [key]: Number(event.target.value) })}
                      className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2 text-sm" />
                  </label>
                ))}
              </div>
              {canFinance && <button type="button" onClick={saveSettings} disabled={busy} className="mt-4 min-h-11 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-60">Save policy</button>}
            </div>
          )}

          <div className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
            <h2 className="text-sm font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Category deposit defaults</h2>
            <div className="mt-3 space-y-4">
              {categories.map((category, index) => (
                <div key={category.id} className="grid gap-2 rounded-xl border p-3 sm:grid-cols-[1fr_auto_auto_auto]" style={{ borderColor: "var(--color-border)" }}>
                  <div>
                    <p className="font-bold text-[var(--color-text)]">{category.name}</p>
                    <p className="text-xs text-[var(--color-text-secondary)]">{category.code.replace("_", " ")} · {category.requires_approval ? "staff approval" : "auto-confirm after payment"}</p>
                  </div>
                  <label className="text-xs font-semibold">Deposit %<input type="number" min={0} max={100} step="0.01" value={category.deposit_percentage} onChange={(event) => setCategories(categories.map((item, i) => i === index ? { ...item, deposit_percentage: event.target.value } : item))} className="block w-24 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-1.5 text-sm" /></label>
                  <label className="text-xs font-semibold">Per guest (GH₵)<input type="number" min={0} step="0.01" value={category.price_per_guest ?? ""} onChange={(event) => setCategories(categories.map((item, i) => i === index ? { ...item, price_per_guest: event.target.value || null } : item))} className="block w-28 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-1.5 text-sm" /></label>
                  <div className="flex items-end gap-2">
                    <label className="flex items-center gap-1 text-xs font-semibold"><input type="checkbox" checked={category.requires_approval} onChange={(event) => setCategories(categories.map((item, i) => i === index ? { ...item, requires_approval: event.target.checked } : item))} /> Approval</label>
                    {canFinance && <button type="button" onClick={() => void saveCategory(category)} disabled={busy} className="min-h-9 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white disabled:opacity-60">Save</button>}
                  </div>
                </div>
              ))}
            </div>
          </div>
        </section>
      )}

      {selected && (
        <div role="dialog" aria-modal="true" aria-label={`Reservation ${selected.reference}`} className="fixed inset-0 z-50 flex justify-end bg-black/40" onClick={() => setSelected(null)}>
          <div className="h-full w-full max-w-2xl overflow-y-auto bg-[var(--color-background)] p-5 shadow-xl" onClick={(event) => event.stopPropagation()}>
            <div className="flex items-start justify-between gap-3">
              <div>
                <p className="text-xs font-bold uppercase tracking-[0.2em] text-[var(--color-accent)]">{selected.reference}</p>
                <h2 className="text-xl font-extrabold text-[var(--color-text)]">{selected.category.name}</h2>
                <p className="text-sm text-[var(--color-text-secondary)]">{when(selected.starts_at)} – {when(selected.ends_at)} · {selected.party_size} guests</p>
              </div>
              <button type="button" onClick={() => setSelected(null)} aria-label="Close" className="min-h-10 rounded-xl border border-[var(--color-border)] px-3 text-sm font-semibold">Close</button>
            </div>

            <dl className="mt-4 grid gap-2 rounded-xl border p-3 text-sm sm:grid-cols-2" style={{ borderColor: "var(--color-border)" }}>
              <div><dt className="text-xs text-[var(--color-text-secondary)]">Status</dt><dd className="font-bold">{selected.status_label} · {selected.payment_status_label}</dd></div>
              <div><dt className="text-xs text-[var(--color-text-secondary)]">Contact</dt><dd className="font-semibold">{selected.contact.name} · {selected.contact.phone}</dd></div>
              <div><dt className="text-xs text-[var(--color-text-secondary)]">Allocation</dt><dd className="font-semibold">{selected.resource_mode === "venue" ? "Exclusive whole venue" : selected.seating_area?.name || selected.tables.map((table) => table.display_name).join(", ")}</dd></div>
              <div><dt className="text-xs text-[var(--color-text-secondary)]">Hold expires</dt><dd className="font-semibold">{selected.hold_expires_at ? when(selected.hold_expires_at) : "—"}</dd></div>
            </dl>

            {selected.special_requests && <p className="mt-3 rounded-xl bg-[var(--color-surface-secondary)] p-3 text-sm">Customer note: “{selected.special_requests}”</p>}

            {selected.financials && (
              <div className="mt-3 rounded-xl border p-3 text-sm" style={{ borderColor: "var(--color-border)" }}>
                <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Financials</p>
                <p className="mt-1">Total {money(selected.financials.price_total)} · Deposit {Number(selected.financials.deposit_percentage)}% = {money(selected.financials.deposit_required)} · Paid {money(selected.financials.amount_paid)}</p>
                <p className="text-xs text-[var(--color-text-secondary)]">Deposit outstanding {money(selected.financials.deposit_outstanding)} · Balance {money(selected.financials.balance)}</p>
              </div>
            )}

            <div className="mt-4 flex flex-wrap gap-2">
              {canApprove && selected.status === "pending" && <button type="button" onClick={() => void action("approve")} disabled={busy} className="min-h-10 rounded-xl bg-[var(--color-success)] px-4 text-sm font-bold text-white disabled:opacity-60"><CheckCircle2 className="mr-1 inline h-4 w-4" />Approve</button>}
              {canApprove && ["pending", "awaiting_payment"].includes(selected.status) && <button type="button" onClick={() => void action("confirm")} disabled={busy} className="min-h-10 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-60">Confirm</button>}
              {canApprove && ["pending", "awaiting_payment"].includes(selected.status) && <button type="button" onClick={() => void action("decline", { reason: window.prompt("Reason for declining?") ?? undefined })} disabled={busy} className="min-h-10 rounded-xl border border-[var(--color-danger)] px-4 text-sm font-bold text-[var(--color-danger)] disabled:opacity-60"><XCircle className="mr-1 inline h-4 w-4" />Decline</button>}
              {canManage && selected.status === "confirmed" && <button type="button" onClick={() => void action("complete")} disabled={busy} className="min-h-10 rounded-xl border border-[var(--color-border)] px-4 text-sm font-semibold">Mark completed</button>}
              {canCancel && ["pending", "awaiting_payment", "confirmed"].includes(selected.status) && <button type="button" onClick={() => void action("cancel", { reason: window.prompt("Cancellation reason?") ?? undefined })} disabled={busy} className="min-h-10 rounded-xl border border-[var(--color-danger)] px-4 text-sm font-bold text-[var(--color-danger)]">Cancel</button>}
            </div>

            {canFinance && selected.financials && (
              <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <div className="rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                  <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Deposit override</p>
                  <div className="mt-2 flex gap-2">
                    <input type="number" min={0} max={100} step="0.01" value={depositForm.deposit_percentage} onChange={(event) => setDepositForm({ ...depositForm, deposit_percentage: event.target.value })} className="w-24 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-1.5 text-sm" aria-label="Deposit percentage" />
                    <input value={depositForm.reason} onChange={(event) => setDepositForm({ ...depositForm, reason: event.target.value })} placeholder="Reason" className="min-w-0 flex-1 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-1.5 text-sm" />
                  </div>
                  <button type="button" onClick={saveDeposit} disabled={busy || depositForm.deposit_percentage === ""} className="mt-2 min-h-9 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white disabled:opacity-60">Apply deposit</button>
                </div>
                <div className="rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                  <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Price estimate</p>
                  <div className="mt-2 flex gap-2">
                    <input value={priceForm.price_total} onChange={(event) => setPriceForm({ ...priceForm, price_total: event.target.value })} className="w-24 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-1.5 text-sm" aria-label="Reservation total" />
                    <input value={priceForm.reason} onChange={(event) => setPriceForm({ ...priceForm, reason: event.target.value })} placeholder="Reason" className="min-w-0 flex-1 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-1.5 text-sm" />
                  </div>
                  <button type="button" onClick={savePrice} disabled={busy || !priceForm.price_total} className="mt-2 min-h-9 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white disabled:opacity-60">Set price</button>
                </div>
              </div>
            )}

            {canManage && selected.resource_mode === "table" && tables.length > 0 && (
              <div className="mt-4 rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Reallocate tables</p>
                <div className="mt-2 flex flex-wrap gap-2">
                  {tables.filter((table) => table.is_active && table.booking_eligible).map((table) => (
                    <label key={table.id} className="flex items-center gap-1 rounded-lg border border-[var(--color-border)] px-2 py-1 text-xs font-semibold">
                      <input type="checkbox" checked={tableIds.includes(table.id)} onChange={(event) => setTableIds(event.target.checked ? [...tableIds, table.id] : tableIds.filter((id) => id !== table.id))} />
                      {table.display_name || `Table ${table.table_number}`} · {table.capacity}
                    </label>
                  ))}
                </div>
                <button type="button" onClick={saveTables} disabled={busy || tableIds.length === 0} className="mt-2 min-h-9 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white disabled:opacity-60">Save tables</button>
              </div>
            )}

            {canManage && (
              <div className="mt-4 rounded-xl border p-3" style={{ borderColor: "var(--color-border)" }}>
                <label className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]" htmlFor="internal-notes">Internal notes</label>
                <textarea id="internal-notes" rows={3} value={notes} onChange={(event) => setNotes(event.target.value)} className="mt-2 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-2 text-sm" />
                <button type="button" onClick={saveNotes} disabled={busy} className="mt-2 min-h-9 rounded-lg border border-[var(--color-border)] px-3 text-xs font-semibold">Save notes</button>
              </div>
            )}

            {selected.events && selected.events.length > 0 && (
              <div className="mt-4">
                <p className="text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">History</p>
                <ul className="mt-2 space-y-1 text-xs text-[var(--color-text-secondary)]">
                  {selected.events.map((event, index) => (
                    <li key={index}>{when(event.created_at ?? "")} · {event.event_type.replace(/_/g, " ")}{event.to_status ? ` → ${event.to_status.replace(/_/g, " ")}` : ""}{event.notes ? ` · ${event.notes}` : ""}</li>
                  ))}
                </ul>
              </div>
            )}
          </div>
        </div>
      )}
    </div>
  );
}
