import { useEffect, useState } from "react";
import api from "@/lib/api";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th } from "@/components/inventory/InventoryUi";

type SeatingArea = {
  id: number;
  name: string;
  description: string;
  capacity: number;
  is_active: boolean;
};

export default function AdminSeatingAreasPage() {
  const [areas, setAreas] = useState<SeatingArea[]>([]);

  useEffect(() => {
    api.get<{ data: SeatingArea[] }>("/admin/seating-areas").then((res) => setAreas(res.data.data || []));
  }, []);

  return (
    <div className="space-y-6">
      <PageHeader title="Seating Areas" subtitle="Dining rooms, outdoor courtyard, and private chef suites." />
      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Area</Th>
                <Th>Description</Th>
                <Th>Capacity</Th>
                <Th>Status</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {areas.map((area) => (
                <tr key={area.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td className="font-semibold">{area.name}</Td>
                  <Td className="text-[var(--color-text-secondary)]">{area.description}</Td>
                  <Td className="tabular-nums">{area.capacity} guests</Td>
                  <Td>
                    <StatusPill label={area.is_active ? "Active" : "Inactive"} tone={area.is_active ? "success" : "neutral"} />
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-2.5 md:hidden">
          {areas.map((area) => (
            <div key={area.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="font-display text-sm font-bold text-[var(--color-text)]">{area.name}</p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{area.description}</p>
                </div>
                <StatusPill label={area.is_active ? "Active" : "Inactive"} tone={area.is_active ? "success" : "neutral"} />
              </div>
              <p className="mt-2 text-xs font-semibold tabular-nums text-[var(--color-accent)]">Capacity: {area.capacity} guests</p>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
