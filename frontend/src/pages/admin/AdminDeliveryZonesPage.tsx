import { useEffect, useState, type FormEvent } from "react";
import { Plus } from "lucide-react";
import api from "@/lib/api";
import type { DeliveryZone } from "@/types/api";
import { formatCedis } from "@/lib/hospitality";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { PageHeader, Panel, StatusPill, buttonPrimary, inputClass } from "@/components/inventory/InventoryUi";

// Every zone is loaded at once, so the table sorts and pages in the browser.
const columns: DataTableColumn<DeliveryZone>[] = [
  { key: "name", label: "Zone", cardTitle: true, cellClassName: "font-semibold", sortValue: (zone) => zone.name, sortType: "text", render: (zone) => zone.name },
  {
    key: "coverage",
    label: "Coverage",
    sortValue: (zone) => zone.description,
    sortType: "text",
    render: (zone) => <span className="text-[var(--color-text-secondary)]">{zone.description || "—"}</span>,
  },
  {
    key: "fee",
    label: "Fee",
    align: "right",
    sortValue: (zone) => zone.delivery_fee,
    sortType: "currency",
    render: (zone) => <span className="tabular-nums font-bold">{formatCedis(zone.delivery_fee)}</span>,
  },
  {
    key: "status",
    label: "Status",
    sortValue: (zone) => (zone.is_active ? "Active" : "Paused"),
    sortType: "status",
    render: (zone) => <StatusPill label={zone.is_active ? "Active" : "Paused"} tone={zone.is_active ? "success" : "neutral"} />,
  },
];

export default function AdminDeliveryZonesPage() {
  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [loading, setLoading] = useState(true);
  const [name, setName] = useState("");
  const [fee, setFee] = useState("25");
  const [description, setDescription] = useState("");

  const load = async () => {
    const res = await api.get<{ data: DeliveryZone[] }>("/admin/delivery-zones");
    setZones(res.data.data || []);
  };

  useEffect(() => {
    void load().finally(() => setLoading(false));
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
        <DataTable
          columns={columns}
          rows={zones}
          rowKey={(zone) => zone.id}
          caption="Delivery zones"
          loading={loading}
          emptyLabel="No delivery zones to show."
        />
      </Panel>
    </div>
  );
}
