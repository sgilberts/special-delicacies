import { useEffect, useState } from "react";
import api from "@/lib/api";
import type { ReservationRecord } from "@/types/api";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th } from "@/components/inventory/InventoryUi";
import { focusRowClass, useFocusHighlight } from "@/hooks/useFocusHighlight";

const RESERVATION_STATUSES = ["pending", "confirmed", "seated", "completed", "cancelled", "no_show"] as const;

export default function AdminReservationsPage() {
  const [rows, setRows] = useState<ReservationRecord[]>([]);
  const focusedId = useFocusHighlight("reservation");

  const load = async () => {
    const res = await api.get<{ data: ReservationRecord[] }>("/admin/reservations");
    setRows(res.data.data || []);
  };

  useEffect(() => {
    void load();
  }, []);

  const updateStatus = async (id: number, status: string) => {
    await api.patch(`/admin/reservations/${id}/status`, { status });
    await load();
  };

  const toneFor = (s: string) =>
    s === "confirmed" || s === "completed" ? "success" : s === "cancelled" || s === "no_show" ? "danger" : "warning";

  return (
    <div className="space-y-6">
      <PageHeader title="Reservations" subtitle="Approve private dining bookings and manage guest arrivals." />
      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Reference</Th>
                <Th>Guest</Th>
                <Th>Party / Area</Th>
                <Th>Time</Th>
                <Th>Status</Th>
                <Th>Update</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {rows.map((r) => (
                <tr
                  key={r.id}
                  data-focus-record={r.id}
                  className={`hover:bg-[var(--color-surface-secondary)]/50 ${focusRowClass(focusedId, r.id)}`}
                >
                  <Td className="font-mono text-xs font-bold">{r.reference}</Td>
                  <Td>
                    <p className="font-semibold">{r.customer_name}</p>
                    <p className="text-xs text-[var(--color-text-secondary)]">{r.customer_phone}</p>
                  </Td>
                  <Td>
                    {r.party_size} guests · {r.seating_area_name}
                  </Td>
                  <Td className="text-xs text-[var(--color-text-secondary)]">{new Date(r.starts_at).toLocaleString()}</Td>
                  <Td>
                    <StatusPill label={r.status.replace(/_/g, " ")} tone={toneFor(r.status)} />
                  </Td>
                  <Td>
                    <select
                      aria-label={`Status for ${r.reference}`}
                      value={r.status}
                      onChange={(e) => void updateStatus(r.id, e.target.value)}
                      className="min-h-[38px] rounded-xl border border-[var(--color-border)] bg-[var(--color-input-background)] px-3 py-1.5 text-xs font-semibold text-[var(--color-text)]"
                    >
                      {RESERVATION_STATUSES.map((s) => (
                        <option key={s} value={s}>
                          {s.replace(/_/g, " ")}
                        </option>
                      ))}
                    </select>
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-3 md:hidden">
          {rows.map((r) => (
            <div
              key={r.id}
              data-focus-record={r.id}
              className={`rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5 space-y-2.5 ${focusRowClass(focusedId, r.id)}`}
            >
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="font-mono text-xs font-bold text-[var(--color-accent)]">{r.reference}</p>
                  <p className="mt-0.5 font-display text-sm font-bold text-[var(--color-text)]">{r.customer_name}</p>
                  <p className="text-xs text-[var(--color-text-secondary)]">{r.customer_phone}</p>
                </div>
                <StatusPill label={r.status.replace(/_/g, " ")} tone={toneFor(r.status)} />
              </div>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {r.party_size} guests · {r.seating_area_name} · {new Date(r.starts_at).toLocaleString()}
              </p>
              <div className="flex items-center justify-between border-t border-[var(--color-border)] pt-2.5">
                <span className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Update state</span>
                <select
                  aria-label={`Status for ${r.reference}`}
                  value={r.status}
                  onChange={(e) => void updateStatus(r.id, e.target.value)}
                  className="min-h-[38px] rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-1.5 text-xs font-bold text-[var(--color-text)]"
                >
                  {RESERVATION_STATUSES.map((s) => (
                    <option key={s} value={s}>
                      {s.replace(/_/g, " ")}
                    </option>
                  ))}
                </select>
              </div>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
