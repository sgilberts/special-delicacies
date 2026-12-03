import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ChefHat } from "lucide-react";
import api from "@/lib/api";

type ProductionItem = { description: string; quantity: string; notes: string | null; special_instructions: string | null };
type ProductionRow = {
  reference: string;
  id: number;
  event_name: string;
  event_date: string;
  service_time: string | null;
  guest_count: number | null;
  fulfilment_method: string;
  venue_name: string | null;
  venue_address: string | null;
  status: string;
  customer: string | null;
  organisation: string | null;
  assigned_staff: string | null;
  items: ProductionItem[];
  stage: string;
  prep_notes: string | null;
  dispatch_notes: string | null;
  next_stages: string[];
};
type Staff = { id: number; name: string };

const border = { borderColor: "var(--color-border)" } as const;
const field = "min-h-10 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";

const stageLabels: Record<string, string> = {
  production_planning: "Production planning", scheduled_for_preparation: "Scheduled", preparing: "Preparing",
  quality_check: "Quality check", packed: "Packed", ready_for_collection: "Ready for collection",
  ready_for_dispatch: "Ready for dispatch", dispatched: "Dispatched", delivered: "Delivered",
  collected: "Collected", completed: "Completed", cancelled: "Cancelled",
};

export default function AdminCateringProductionPage() {
  const [rows, setRows] = useState<ProductionRow[]>([]);
  const [staff, setStaff] = useState<Staff[]>([]);
  const [stageFilter, setStageFilter] = useState("");
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [busy, setBusy] = useState(false);
  const [draft, setDraft] = useState<Record<number, { prep_notes: string; assigned_staff_id: string; dispatch_notes: string; cancelReason: string }>>({});

  const load = useCallback(async () => {
    const params: Record<string, string> = {};
    if (stageFilter) params.stage = stageFilter;
    const [list, staffResponse] = await Promise.all([
      api.get<{ data: ProductionRow[] }>("/admin/catering/production", { params }),
      api.get<{ data: Staff[] }>("/admin/catering/staff").catch(() => null),
    ]);
    setRows(list.data.data);
    if (staffResponse) setStaff(staffResponse.data.data);
    setDraft((current) => {
      const next = { ...current };
      for (const row of list.data.data) {
        if (!next[row.id]) next[row.id] = { prep_notes: row.prep_notes ?? "", assigned_staff_id: "", dispatch_notes: row.dispatch_notes ?? "", cancelReason: "" };
      }
      return next;
    });
  }, [stageFilter]);

  useEffect(() => { void load().catch(() => setError("We could not load the production board.")); }, [load]);

  async function act(id: number, path: string, body: Record<string, unknown>, message: string) {
    setBusy(true); setError(""); setNotice("");
    try {
      await api.post(`/admin/catering/${id}${path}`, body);
      setNotice(message);
      await load();
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "That action could not be completed.");
    } finally { setBusy(false); }
  }

  async function savePlanning(id: number, message: string) {
    const values = draft[id];
    setBusy(true); setError(""); setNotice("");
    try {
      await api.patch(`/admin/catering/${id}/production`, {
        prep_notes: values?.prep_notes ?? null,
        dispatch_notes: values?.dispatch_notes ?? null,
        assigned_staff_id: values?.assigned_staff_id ? Number(values.assigned_staff_id) : null,
      });
      setNotice(message);
      await load();
    } catch (exception: unknown) {
      setError((exception as { response?: { data?: { message?: string } } }).response?.data?.message || "We could not save the planning details.");
    } finally { setBusy(false); }
  }

  return (
    <div className="space-y-5 p-4 sm:p-6">
      <header className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="flex items-center gap-2 text-2xl font-bold text-[var(--color-text)]"><ChefHat size={24} /> Catering production board</h1>
          <p className="text-sm text-[var(--color-text-secondary)]">Plan confirmed catering orders and record preparation, quality, packing, dispatch and completion.</p>
        </div>
        <div className="flex flex-wrap gap-2">
          <select className={`${field} w-auto`} style={border} value={stageFilter} onChange={(e) => setStageFilter(e.target.value)} aria-label="Filter by stage">
            <option value="">All stages</option>
            {Object.entries(stageLabels).map(([value, text]) => <option key={value} value={value}>{text}</option>)}
          </select>
          <Link to="/admin/catering" className="inline-flex min-h-10 items-center rounded-xl border px-4 text-sm font-semibold text-[var(--color-text)] no-underline" style={border}>Catering requests</Link>
        </div>
      </header>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}
      {notice && <p role="status" className="rounded-xl bg-[var(--color-success)]/10 p-3 text-sm text-[var(--color-text)]">{notice}</p>}

      {rows.length === 0 && <p className="rounded-2xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={border}>No confirmed catering orders are in production.</p>}

      <div className="grid gap-4 lg:grid-cols-2">
        {rows.map((row) => {
          const values = draft[row.id] ?? { prep_notes: "", assigned_staff_id: "", dispatch_notes: "", cancelReason: "" };
          const canCancel = ["production_planning", "scheduled_for_preparation"].includes(row.stage);
          return (
            <article key={row.id} className="rounded-2xl border bg-[var(--color-surface)] p-4" style={border}>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <h2 className="font-bold text-[var(--color-text)]">{row.event_name}</h2>
                  <p className="text-xs text-[var(--color-text-secondary)]">{row.event_date}{row.service_time ? ` · ${row.service_time}` : ""} · {row.guest_count ?? "—"} guests · {row.fulfilment_method === "delivery" ? "Delivery" : "Collection"}</p>
                  <p className="text-xs text-[var(--color-text-secondary)]">{row.customer ?? row.organisation ?? "Guest"}{row.assigned_staff ? ` · ${row.assigned_staff}` : ""}</p>
                </div>
                <span className="rounded-full bg-[var(--color-accent)]/10 px-3 py-1 text-xs font-bold text-[var(--color-accent)]">{stageLabels[row.stage] ?? row.stage}</span>
              </div>

              {row.fulfilment_method === "delivery" && (row.venue_name || row.venue_address) && <p className="mt-2 text-xs text-[var(--color-text-secondary)]">Deliver to: {row.venue_name} {row.venue_address}</p>}

              <ul className="mt-3 space-y-1 border-t pt-2 text-sm" style={{ borderColor: "var(--color-border)" }}>
                {row.items.map((item, index) => (
                  <li key={`${item.description}-${index}`}>
                    <span className="font-semibold text-[var(--color-text)]">{parseFloat(item.quantity)} × {item.description}</span>
                    {(item.notes || item.special_instructions) && <span className="block text-xs text-[var(--color-text-secondary)]">{[item.notes, item.special_instructions].filter(Boolean).join(" · ")}</span>}
                  </li>
                ))}
              </ul>

              <div className="mt-3 grid gap-2">
                <textarea className="min-h-16 w-full rounded-xl border bg-[var(--color-surface)] p-3 text-sm" style={border} placeholder="Internal preparation notes" value={values.prep_notes} onChange={(e) => setDraft({ ...draft, [row.id]: { ...values, prep_notes: e.target.value } })} />
                <div className="grid gap-2 sm:grid-cols-[1fr_auto]">
                  <select className={field} style={border} value={values.assigned_staff_id} onChange={(e) => setDraft({ ...draft, [row.id]: { ...values, assigned_staff_id: e.target.value } })} aria-label={`Assign staff for ${row.event_name}`}>
                    <option value="">Keep current assignee</option>
                    {staff.map((member) => <option key={member.id} value={member.id}>{member.name}</option>)}
                  </select>
                  <button type="button" disabled={busy} onClick={() => void savePlanning(row.id, "Production planning saved.")} className="min-h-10 rounded-lg border px-3 text-xs font-semibold" style={border}>Save planning</button>
                </div>
                {row.next_stages.includes("dispatched") && <input className={field} style={border} placeholder="Dispatch notes (driver, vehicle, time)" value={values.dispatch_notes} onChange={(e) => setDraft({ ...draft, [row.id]: { ...values, dispatch_notes: e.target.value } })} />}
              </div>

              <div className="mt-3 flex flex-wrap gap-2">
                {row.next_stages.filter((stage) => stage !== "cancelled").map((stage) => (
                  <button key={stage} type="button" disabled={busy} onClick={() => void act(row.id, "/stage", { stage, dispatch_notes: values.dispatch_notes || undefined }, `Moved to ${stageLabels[stage] ?? stage}.`)} className="min-h-10 rounded-lg bg-[var(--color-accent)] px-3 text-xs font-bold text-white disabled:opacity-60">
                    {stageLabels[stage] ?? stage}
                  </button>
                ))}
              </div>

              {canCancel && (
                <div className="mt-3 flex flex-wrap gap-2 border-t pt-3" style={{ borderColor: "var(--color-border)" }}>
                  <input className={`${field} flex-1`} style={border} placeholder="Cancellation reason" value={values.cancelReason} onChange={(e) => setDraft({ ...draft, [row.id]: { ...values, cancelReason: e.target.value } })} />
                  <button type="button" disabled={busy || values.cancelReason.trim().length < 3} onClick={() => void act(row.id, "/cancel", { reason: values.cancelReason }, "Catering order cancelled.")} className="min-h-10 rounded-lg border px-3 text-xs font-semibold text-[var(--color-danger)] disabled:opacity-50" style={border}>Cancel order</button>
                </div>
              )}
            </article>
          );
        })}
      </div>
    </div>
  );
}
