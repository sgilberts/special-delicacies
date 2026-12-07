import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, MapPin, Pencil, Plus, Star, Trash2 } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useCustomerAccount } from "@/app/providers/useCustomerAccount";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import { formatCedis } from "@/lib/hospitality";
import type { DeliveryZone } from "@/types/api";

type SavedAddress = {
  id: number;
  label: string;
  contact_name: string;
  contact_phone: string;
  delivery_zone_id: number | null;
  zone_name: string | null;
  address_line: string;
  city: string;
  area: string | null;
  delivery_instructions: string | null;
  is_default: boolean;
};

type Profile = { name: string; phone: string; email: string | null };

const emptyForm = {
  label: "Home",
  delivery_zone_id: "",
  address_line: "",
  city: "",
  contact_name: "",
  contact_phone: "",
  delivery_instructions: "",
};

export default function CustomerAddressesPage() {
  const account = useCustomerAccount();
  const addressesState = useCustomerDataset<SavedAddress[]>("addresses");
  const profileState = useCustomerDataset<Profile>("profile");
  const refreshAddresses = addressesState.refresh;
  const addresses = addressesState.data ?? [];
  const setAddresses = (next: SavedAddress[]) => account.setDataset("addresses", next);

  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [form, setForm] = useState({ ...emptyForm });
  const [editingId, setEditingId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const displayError = error || addressesState.error;
  const showLoading = loading && addresses.length === 0;

  // Delivery zones are public reference data and are not part of the account
  // cache; the address list and profile come from the preloaded cache.
  const load = useCallback(async () => {
    setError("");
    try {
      const zoneResponse = await customerApi.get<{ data: DeliveryZone[] }>("/delivery-zones");
      const loadedZones = (zoneResponse.data.data || []).filter((zone) => zone.is_active !== false);
      setZones(loadedZones);
      setForm((current) => ({
        ...current,
        delivery_zone_id: current.delivery_zone_id || (loadedZones[0] ? String(loadedZones[0].id) : ""),
        city: current.city || loadedZones[0]?.name || "",
      }));
    } catch {
      setError("We could not load your saved addresses or delivery zones.");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void load();
  }, [load]);

  // Seed the recipient fields from the cached profile without overwriting typing.
  useEffect(() => {
    const profile = profileState.data;
    if (!profile) return;
    setForm((current) => ({
      ...current,
      contact_name: current.contact_name || profile.name || "",
      contact_phone: current.contact_phone || profile.phone || "",
    }));
  }, [profileState.data]);

  function resetForm() {
    setEditingId(null);
    setForm({
      ...emptyForm,
      delivery_zone_id: zones[0] ? String(zones[0].id) : "",
      city: zones[0]?.name || "",
    });
  }

  function editAddress(address: SavedAddress) {
    setEditingId(address.id);
    setNotice("");
    setError("");
    setForm({
      label: address.label,
      delivery_zone_id: address.delivery_zone_id ? String(address.delivery_zone_id) : "",
      address_line: address.address_line,
      city: address.city,
      contact_name: address.contact_name,
      contact_phone: address.contact_phone,
      delivery_instructions: address.delivery_instructions || "",
    });
    window.scrollTo({ top: 0, behavior: "smooth" });
  }

  async function saveAddress(event: FormEvent) {
    event.preventDefault();
    setBusy(true);
    setError("");
    setNotice("");
    const payload = {
      label: form.label.trim(),
      delivery_zone_id: form.delivery_zone_id ? Number(form.delivery_zone_id) : null,
      address_line: form.address_line.trim(),
      city: form.city.trim(),
      contact_name: form.contact_name.trim(),
      contact_phone: form.contact_phone.trim(),
      delivery_instructions: form.delivery_instructions.trim() || null,
    };
    try {
      if (editingId) {
        const response = await customerApi.patch<{ data: SavedAddress }>(`/customer/addresses/${editingId}`, payload);
        const updated = response.data.data;
        setAddresses(addresses.map((address) => {
          if (address.id === updated.id) return updated;
          return updated.is_default ? { ...address, is_default: false } : address;
        }));
        setNotice("Address updated.");
      } else {
        const response = await customerApi.post<{ data: SavedAddress }>("/customer/addresses", payload);
        const created = response.data.data;
        setAddresses([created, ...(created.is_default ? addresses.map((address) => ({ ...address, is_default: false })) : addresses)]);
        setNotice("Address saved.");
      }
      resetForm();
      void refreshAddresses().catch(() => undefined);
    } catch (err: unknown) {
      const response = (err as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
      const firstFieldError = response?.data?.errors ? Object.values(response.data.errors)[0]?.[0] : undefined;
      setError(firstFieldError || response?.data?.message || "This address could not be saved.");
    } finally {
      setBusy(false);
    }
  }

  async function setDefault(address: SavedAddress) {
    setBusy(true);
    setError("");
    try {
      await customerApi.post(`/customer/addresses/${address.id}/default`);
      setAddresses(addresses.map((row) => ({ ...row, is_default: row.id === address.id })));
      setNotice(`${address.label} is now your default address.`);
    } catch {
      setError("That address could not be made the default.");
    } finally {
      setBusy(false);
    }
  }

  async function removeAddress(address: SavedAddress) {
    setBusy(true);
    setError("");
    try {
      await customerApi.delete(`/customer/addresses/${address.id}`);
      if (editingId === address.id) resetForm();
      setAddresses(addresses.filter((row) => row.id !== address.id));
      setNotice("Address removed.");
    } catch {
      setError("That address could not be removed.");
    } finally {
      setBusy(false);
    }
  }

  const selectedZone = zones.find((zone) => String(zone.id) === form.delivery_zone_id);

  return (
    <div className="mx-auto max-w-4xl space-y-6 px-4 py-8 md:py-10">
      <Link to="/account" className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> Back to account
      </Link>

      <div>
        <h1 className="font-display text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">Saved Delivery Addresses</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Store home or office Accra landmarks for faster checkout.</p>
      </div>

      {notice && <p role="status" className="rounded-xl border border-emerald-500/30 bg-emerald-500/10 p-3 text-sm font-semibold text-emerald-700 dark:text-emerald-300">{notice}</p>}
      {displayError && (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-500/30 bg-rose-500/10 p-3 text-sm font-semibold text-rose-700 dark:text-rose-300">
          <span>{displayError}</span>
          <button type="button" onClick={() => { void load(); void refreshAddresses(); }} className="rounded-lg border border-rose-500/40 px-3 py-1 text-xs font-bold">Retry</button>
        </div>
      )}

      {showLoading ? (
        <p className="text-sm text-[var(--color-text-secondary)]">Loading your addresses…</p>
      ) : (
        <div className="grid gap-6 md:grid-cols-2">
          <form onSubmit={saveAddress} className="pub-card space-y-4 p-5 sm:p-6">
            <h2 className="font-display font-extrabold text-[var(--color-text)]">{editingId ? "Edit Address" : "Add New Address"}</h2>

            {zones.length === 0 && (
              <p className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3 text-xs font-semibold text-amber-700 dark:text-amber-300">
                No delivery zones are configured yet, so a zone cannot be selected. Please contact the restaurant.
              </p>
            )}

            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Label</label>
              <input required value={form.label} onChange={(e) => setForm({ ...form, label: e.target.value })} className="pub-input" />
            </div>
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Delivery Zone</label>
              <select
                required
                value={form.delivery_zone_id}
                onChange={(e) => {
                  const zone = zones.find((row) => String(row.id) === e.target.value);
                  setForm({ ...form, delivery_zone_id: e.target.value, city: form.city || zone?.name || "" });
                }}
                className="pub-input"
              >
                {zones.length === 0 && <option value="">No zones available</option>}
                {zones.map((zone) => (
                  <option key={zone.id} value={zone.id}>{zone.name} ({formatCedis(zone.delivery_fee)})</option>
                ))}
              </select>
              {selectedZone?.description && <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">{selectedZone.description}</p>}
            </div>
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Street / Landmark</label>
              <input required value={form.address_line} onChange={(e) => setForm({ ...form, address_line: e.target.value })} placeholder="House 14, Agostino Neto Rd" className="pub-input" />
            </div>
            <div className="grid gap-3 sm:grid-cols-2">
              <div>
                <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">City / Area</label>
                <input required value={form.city} onChange={(e) => setForm({ ...form, city: e.target.value })} className="pub-input" />
              </div>
              <div>
                <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Recipient Name</label>
                <input required value={form.contact_name} onChange={(e) => setForm({ ...form, contact_name: e.target.value })} className="pub-input" />
              </div>
            </div>
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Recipient Telephone</label>
              <input required value={form.contact_phone} onChange={(e) => setForm({ ...form, contact_phone: e.target.value })} placeholder="+233 24 400 0001" className="pub-input" />
            </div>
            <div>
              <label className="mb-1.5 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Rider Instructions</label>
              <input value={form.delivery_instructions} onChange={(e) => setForm({ ...form, delivery_instructions: e.target.value })} placeholder="Call at security gate" className="pub-input" />
            </div>
            <div className="flex flex-wrap gap-2">
              <button type="submit" disabled={busy || zones.length === 0} className="btn-accent">
                <Plus className="h-4 w-4" /> {busy ? "Saving..." : editingId ? "Save Changes" : "Save Address"}
              </button>
              {editingId && (
                <button type="button" onClick={resetForm} className="rounded-xl border border-[var(--color-border)] px-4 text-sm font-bold text-[var(--color-text)]">Cancel</button>
              )}
            </div>
          </form>

          <div className="space-y-3">
            {addresses.length === 0 ? (
              <div className="pub-card p-8 text-center">
                <MapPin className="mx-auto h-8 w-8 text-[var(--color-accent)]" />
                <p className="mt-2 text-sm font-bold text-[var(--color-text)]">No saved addresses yet</p>
                <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Add one using the form to speed up delivery checkout.</p>
              </div>
            ) : (
              addresses.map((addr) => (
                <div key={addr.id} className="pub-card flex items-start justify-between gap-3 p-4">
                  <div className="flex gap-3">
                    <span className="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
                      <MapPin className="h-5 w-5" />
                    </span>
                    <div>
                      <p className="font-display font-bold text-[var(--color-text)]">
                        {addr.label} · {addr.zone_name || addr.city}
                        {addr.is_default && <span className="ml-2 rounded-full bg-[var(--accent-bg)] px-2 py-0.5 text-[10px] font-bold uppercase text-[var(--color-accent)]">Default</span>}
                      </p>
                      <p className="text-sm text-[var(--color-text-secondary)]">{addr.address_line}, {addr.city}</p>
                      <p className="mt-0.5 text-[11px] text-[var(--color-text-secondary)]">{addr.contact_name} · {addr.contact_phone}</p>
                      {addr.delivery_instructions && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{addr.delivery_instructions}</p>}
                    </div>
                  </div>
                  <div className="flex shrink-0 flex-col gap-1">
                    {!addr.is_default && (
                      <button type="button" disabled={busy} onClick={() => void setDefault(addr)} title="Set as default" className="rounded-xl p-2 text-[var(--color-text-secondary)] hover:bg-[var(--accent-bg)] hover:text-[var(--color-accent)]">
                        <Star className="h-4 w-4" />
                      </button>
                    )}
                    <button type="button" disabled={busy} onClick={() => editAddress(addr)} title="Edit address" className="rounded-xl p-2 text-[var(--color-text-secondary)] hover:bg-[var(--accent-bg)] hover:text-[var(--color-accent)]">
                      <Pencil className="h-4 w-4" />
                    </button>
                    <button type="button" disabled={busy} onClick={() => void removeAddress(addr)} title="Remove address" className="rounded-xl p-2 text-rose-500 hover:bg-rose-500/10">
                      <Trash2 className="h-4 w-4" />
                    </button>
                  </div>
                </div>
              ))
            )}
          </div>
        </div>
      )}
    </div>
  );
}
