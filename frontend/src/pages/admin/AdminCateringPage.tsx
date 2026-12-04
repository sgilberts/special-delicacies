import { useEffect, useState } from "react";
import api from "@/lib/api";
import type { CateringRequestRecord } from "@/types/api";
import { formatCedis } from "@/lib/hospitality";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th } from "@/components/inventory/InventoryUi";
import { focusRowClass, useFocusHighlight } from "@/hooks/useFocusHighlight";

export default function AdminCateringPage() {
  const [requests, setRequests] = useState<CateringRequestRecord[]>([]);
  const focusedId = useFocusHighlight("request");

  useEffect(() => {
    api.get<{ data: CateringRequestRecord[] }>("/admin/catering/requests").then((res) => setRequests(res.data.data || []));
  }, []);

  return (
    <div className="space-y-6">
      <PageHeader title="Catering Enquiries & Quotes" subtitle="Review incoming event requests, guest counts, and service styles." />
      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Reference</Th>
                <Th>Contact</Th>
                <Th>Event</Th>
                <Th>Date / Guests</Th>
                <Th>Budget Est.</Th>
                <Th>Status</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {requests.map((c) => (
                <tr
                  key={c.id}
                  data-focus-record={c.id}
                  className={`hover:bg-[var(--color-surface-secondary)]/50 ${focusRowClass(focusedId, c.id)}`}
                >
                  <Td className="font-mono text-xs font-bold">{c.reference}</Td>
                  <Td>
                    <p className="font-semibold">{c.contact_name}</p>
                    <p className="text-xs text-[var(--color-text-secondary)]">{c.contact_phone}</p>
                  </Td>
                  <Td>
                    <p className="font-medium">{c.event_type}</p>
                    <p className="text-xs capitalize text-[var(--color-text-secondary)]">{c.service_style}</p>
                  </Td>
                  <Td className="text-xs">
                    {c.event_date} · <strong className="tabular-nums">{c.guest_count}</strong> guests
                  </Td>
                  <Td className="tabular-nums font-bold">{formatCedis(c.budget_estimate)}</Td>
                  <Td>
                    <StatusPill label={c.status.replace(/_/g, " ")} tone="info" />
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-3 md:hidden">
          {requests.map((c) => (
            <div
              key={c.id}
              data-focus-record={c.id}
              className={`rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5 space-y-2 ${focusRowClass(focusedId, c.id)}`}
            >
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="font-mono text-xs font-bold text-[var(--color-accent)]">{c.reference}</p>
                  <p className="mt-0.5 font-display text-sm font-bold text-[var(--color-text)]">{c.contact_name}</p>
                  <p className="text-xs text-[var(--color-text-secondary)]">{c.contact_phone}</p>
                </div>
                <StatusPill label={c.status.replace(/_/g, " ")} tone="info" />
              </div>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {c.event_type} ({c.service_style}) · {c.event_date} · {c.guest_count} guests
              </p>
              <div className="flex items-center justify-between border-t border-[var(--color-border)] pt-2 text-xs">
                <span className="text-[var(--color-text-secondary)]">Budget Estimate</span>
                <span className="font-display tabular-nums font-bold text-[var(--color-text)]">{formatCedis(c.budget_estimate)}</span>
              </div>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
