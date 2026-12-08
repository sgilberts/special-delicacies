import { useEffect, useState, type FormEvent } from "react";
import { Plus } from "lucide-react";
import api from "@/lib/api";
import type { DeliveryZone } from "@/types/api";
import { formatCedis } from "@/lib/hospitality";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th, buttonPrimary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminDeliveryZonesPage() {
  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [name, setName] = useState("");
  const [fee, setFee] = useState("25");
  const [description, setDescription] = useState("");

  const load = async () => {
    const res = await api.get<{ data: DeliveryZone[] }>("/admin/delivery-zones");
    setZones(res.data.data || []);
  };

  useEffect(() => {
    void load();
  }, []);

  const addZone = async (e: FormEvent) => {
    e.preventDefault();
    await api.post("/admin/delivery-zones", { name, delivery_fee: Number(fee), description });
    setName("");
    setDescription("");
    await load();
  };

  return (
    <div className="space-y-6">
      <PageHeader title="Delivery Zones" subtitle="Accra neighbourhood dispatch zones and flat rider fees." />
      <Panel>
        <form onSubmit={addZone} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <input required value={name} onChange={(e) => setName(e.target.value)} placeholder="Zone name" className={inputClass} />
          <input required type="number" min="0" step="0.5" value={fee} onChange={(e) => setFee(e.target.value)} placeholder="Fee (GHS)" className={inputClass} />
          <input value={description} onChange={(e) => setDescription(e.target.value)} placeholder="Areas covered" className={inputClass} />
          <button type="submit" className={buttonPrimary}>
            <Plus className="h-4 w-4" /> Add Zone
          </button>
        </form>
      </Panel>
      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Zone</Th>
                <Th>Coverage</Th>
                <Th>Fee</Th>
                <Th>Status</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {zones.map((z) => (
                <tr key={z.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td className="font-semibold">{z.name}</Td>
                  <Td className="text-[var(--color-text-secondary)]">{z.description || "—"}</Td>
                  <Td className="tabular-nums font-bold">{formatCedis(z.delivery_fee)}</Td>
                  <Td>
                    <StatusPill label={z.is_active ? "Active" : "Paused"} tone={z.is_active ? "success" : "neutral"} />
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-2.5 md:hidden">
          {zones.map((z) => (
            <div key={z.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5 space-y-2">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="font-display text-sm font-bold text-[var(--color-text)]">{z.name}</p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">{z.description || "—"}</p>
                </div>
                <StatusPill label={z.is_active ? "Active" : "Paused"} tone={z.is_active ? "success" : "neutral"} />
              </div>
              <div className="flex items-center justify-between border-t border-[var(--color-border)] pt-2 text-xs">
                <span className="text-[var(--color-text-secondary)]">Flat Rider Fee</span>
                <span className="font-display tabular-nums font-bold text-[var(--color-text)]">{formatCedis(z.delivery_fee)}</span>
              </div>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
