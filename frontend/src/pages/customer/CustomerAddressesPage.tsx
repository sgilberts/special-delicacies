import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, MapPin, Plus, Trash2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { formatCedis } from "@/lib/hospitality";
import type { DeliveryZone } from "@/types/api";

type SavedAddress = {
  id: number;
  label: string;
  delivery_zone_id: number;
  zone_name: string;
  address_line: string;
  instructions: string;
  is_default: boolean;
};

export default function CustomerAddressesPage() {
  const [addresses, setAddresses] = useState<SavedAddress[]>([]);
  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [label, setLabel] = useState("Home");
  const [zoneId, setZoneId] = useState<number>(1);
  const [addressLine, setAddressLine] = useState("");
  const [instructions, setInstructions] = useState("");
  const [busy, setBusy] = useState(false);

  const load = async () => {
    const [aRes, zRes] = await Promise.all([
      customerApi.get<{ data: SavedAddress[] }>("/customer/addresses"),
      customerApi.get<{ data: DeliveryZone[] }>("/delivery-zones"),
    ]);
    setAddresses(aRes.data.data || []);
    const loadedZones = zRes.data.data || [];
    setZones(loadedZones);
    if (loadedZones[0]) setZoneId((prev) => prev || loadedZones[0].id);
  };

  useEffect(() => {
    void load();
  }, []);

  const addAddress = async (e: FormEvent) => {
    e.preventDefault();
    setBusy(true);
    try {
      await customerApi.post("/customer/addresses", {
        label,
        delivery_zone_id: zoneId,
        address_line: addressLine,
        instructions,
      });
      setAddressLine("");
      setInstructions("");
      await load();
    } finally {
      setBusy(false);
    }
  };

  const removeAddress = async (id: number) => {
    await customerApi.delete(`/customer/addresses/${id}`);
    await load();
  };

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to account
      </Link>

      <div>
        <h1 className="font-display text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">Saved Delivery Addresses</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Store home or office Accra landmarks for faster checkout.</p>
      </div>

      <div className="grid gap-6 md:grid-cols-2">
        <form onSubmit={addAddress} className="pub-card space-y-4 p-5 sm:p-6">
          <h2 className="font-display font-extrabold text-[var(--color-text)]">Add New Address</h2>
          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Label</label>
            <input required value={label} onChange={(e) => setLabel(e.target.value)} className="pub-input" />
          </div>
          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Delivery Zone</label>
            <select value={zoneId} onChange={(e) => setZoneId(Number(e.target.value))} className="pub-input">
              {zones.map((z) => (
                <option key={z.id} value={z.id}>{z.name} ({formatCedis(z.delivery_fee)})</option>
              ))}
            </select>
          </div>
          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Street / Landmark</label>
            <input required value={addressLine} onChange={(e) => setAddressLine(e.target.value)} placeholder="House 14, Agostino Neto Rd" className="pub-input" />
          </div>
          <div>
            <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Rider Instructions</label>
            <input value={instructions} onChange={(e) => setInstructions(e.target.value)} placeholder="Call at security gate" className="pub-input" />
          </div>
          <button type="submit" disabled={busy} className="btn-accent">
            <Plus className="h-4 w-4" /> {busy ? "Saving..." : "Save Address"}
          </button>
        </form>

        <div className="space-y-3">
          {addresses.map((addr) => (
            <div key={addr.id} className="pub-card flex items-start justify-between gap-3 p-4">
              <div className="flex gap-3">
                <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
                  <MapPin className="h-5 w-5" />
                </span>
                <div>
                  <p className="font-display font-bold text-[var(--color-text)]">{addr.label} · {addr.zone_name}</p>
                  <p className="text-sm text-[var(--color-text-secondary)]">{addr.address_line}</p>
                  {addr.instructions && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{addr.instructions}</p>}
                </div>
              </div>
              <button type="button" onClick={() => void removeAddress(addr.id)} className="rounded-xl p-2 text-rose-500 hover:bg-rose-500/10">
                <Trash2 className="h-4 w-4" />
              </button>
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
