import { useCallback, useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, MapPin, Plus } from "lucide-react";
import customerApi from "@/lib/customerApi";
import { useCustomerAccount } from "@/app/providers/useCustomerAccount";
import { useCustomerDataset } from "@/app/providers/useCustomerDataset";
import { formatCedis } from "@/lib/hospitality";
import type { DeliveryZone } from "@/types/api";
import PageHeader from "@/components/public/PageHeader";
import { useConfirm } from "@/components/ui/ConfirmDialog";
import { MotionCard, MotionPage } from "@/components/ui/MotionPrimitives";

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
  region: string | null;
  delivery_instructions: string | null;
  is_default: boolean;
  is_active: boolean;
};

type Profile = { name: string; phone: string; email: string | null };

const emptyForm = {
  label: "Home",
  delivery_zone_id: "",
  address_line: "",
  city: "",
  area: "",
  region: "",
  contact_name: "",
  contact_phone: "",
  delivery_instructions: "",
  is_default: false,
};

type TextField = Exclude<keyof typeof emptyForm, "is_default">;

export default function CustomerAddressesPage() {
  const confirm = useConfirm();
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
      area: address.area ?? "",
      region: address.region ?? "",
      contact_name: address.contact_name,
      contact_phone: address.contact_phone,
      delivery_instructions: address.delivery_instructions || "",
      is_default: address.is_default,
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
      area: form.area.trim() || null,
      region: form.region.trim() || null,
      contact_name: form.contact_name.trim(),
      contact_phone: form.contact_phone.trim(),
      delivery_instructions: form.delivery_instructions.trim() || null,
      is_default: form.is_default,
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
    const confirmed = await confirm({
      title: "Delete this address?",
      message: `${address.label} will be removed from your address book.`,
      confirmLabel: "Delete address",
      tone: "danger",
    });
    if (!confirmed) return;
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

  async function toggleActive(address: SavedAddress) {
    setBusy(true);
    setError("");
    setNotice("");
    try {
      const response = await customerApi.patch<{ data: SavedAddress }>(`/customer/addresses/${address.id}`, {
        is_active: !address.is_active,
      });
      const updated = response.data.data;
      setAddresses(addresses.map((row) => (row.id === updated.id ? updated : row)));
      setNotice(address.is_active ? "Address deactivated." : "Address activated.");
    } catch {
      setError("This address could not be updated.");
    } finally {
      setBusy(false);
    }
  }

  const text = (key: TextField, label: string, options: { type?: string; required?: boolean; span?: boolean; placeholder?: string } = {}) => (
    <label className={`sd-field ${options.span ? "sm:col-span-2" : ""}`}>
      <span className="sd-field-label">{label}</span>
      <input
        required={options.required}
        type={options.type ?? "text"}
        value={form[key]}
        placeholder={options.placeholder}
        onChange={(event) => setForm({ ...form, [key]: event.target.value })}
        className="sd-input"
      />
    </label>
  );

  const selectedZone = zones.find((zone) => String(zone.id) === form.delivery_zone_id);

  return (
    <div>
      <PageHeader
        eyebrow="Your account"
        title="Delivery addresses"
        subtitle="Saved addresses belong to your customer account. They are never shared with organisations, memberships or staff records."
        align="start"
        actions={
          <Link to="/account" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={15} aria-hidden="true" /> Back to account
          </Link>
        }
      />

      <MotionPage className="sd-container grid gap-8 py-8 sm:py-10">
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {displayError && (
          <div role="alert" className="flex flex-wrap items-center justify-between gap-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">
            <span>{displayError}</span>
            <button type="button" onClick={() => { void load(); void refreshAddresses(); }} className="sd-btn sd-btn--ghost sd-btn--sm">Retry</button>
          </div>
        )}

        <section aria-labelledby="address-list-heading">
          <h2 id="address-list-heading" className="sd-eyebrow mb-3">Your addresses</h2>
          {showLoading ? (
            <p className="text-sm text-[var(--color-text-secondary)]">Loading your addresses…</p>
          ) : addresses.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">You have not saved an address yet.</p>
          ) : (
            <div className="grid gap-3 sm:grid-cols-2">
              {addresses.map((address) => (
                <MotionCard key={address.id}>
                  <article className="sd-card flex flex-col gap-2 p-4 sm:p-5 h-full">
                    <div className="flex flex-wrap items-center gap-2">
                      <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                        <MapPin size={16} aria-hidden="true" />
                      </span>
                      <h3 className="sd-headline-sm">{address.label}</h3>
                      {address.is_default && <span className="sd-chip sd-chip--accent">Default</span>}
                      {!address.is_active && <span className="sd-chip">Inactive</span>}
                    </div>
                    <p className="sd-label text-[var(--color-text)]">{address.contact_name} · {address.contact_phone}</p>
                    <p className="sd-body text-[var(--color-text-secondary)]">
                      {address.address_line}
                      {address.area ? `, ${address.area}` : ""}, {address.city}
                      {address.region ? `, ${address.region}` : ""}
                      {address.zone_name ? ` · ${address.zone_name}` : ""}
                    </p>
                    {address.delivery_instructions && <p className="sd-body text-[var(--color-text-secondary)]">Note: {address.delivery_instructions}</p>}
                    <div className="mt-auto flex flex-wrap gap-2 pt-3">
                      <button type="button" onClick={() => editAddress(address)} className="sd-btn sd-btn--secondary sd-btn--sm">Edit</button>
                      {!address.is_default && <button type="button" disabled={busy} onClick={() => void setDefault(address)} className="sd-btn sd-btn--ghost sd-btn--sm">Set default</button>}
                      <button type="button" disabled={busy} onClick={() => void toggleActive(address)} className="sd-btn sd-btn--ghost sd-btn--sm">{address.is_active ? "Deactivate" : "Activate"}</button>
                      <button type="button" disabled={busy} onClick={() => void removeAddress(address)} className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]">Delete</button>
                    </div>
                  </article>
                </MotionCard>
              ))}
            </div>
          )}
        </section>

        <section className="sd-panel">
          <h2 className="sd-headline-md">{editingId ? "Edit address" : "Add an address"}</h2>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Your first address becomes the default automatically.</p>

          {zones.length === 0 && (
            <p className="sd-inset mt-3 p-3 text-sm text-[var(--color-text-secondary)]">
              No delivery zones are configured yet, so a zone cannot be selected. Please contact the restaurant.
            </p>
          )}

          <form onSubmit={saveAddress} className="mt-5 grid gap-4 sm:grid-cols-2">
            {text("label", "Label", { required: true, placeholder: "Home, Office…" })}
            <label className="sd-field">
              <span className="sd-field-label">Delivery zone</span>
              <select
                required
                value={form.delivery_zone_id}
                onChange={(event) => {
                  const zone = zones.find((row) => String(row.id) === event.target.value);
                  setForm({ ...form, delivery_zone_id: event.target.value, city: form.city || zone?.name || "" });
                }}
                className="sd-select"
              >
                {zones.length === 0 && <option value="">No zones available</option>}
                {zones.map((zone) => (
                  <option key={zone.id} value={zone.id}>{zone.name} ({formatCedis(zone.delivery_fee)})</option>
                ))}
              </select>
              {selectedZone?.description && <span className="mt-1 text-[11px] text-[var(--color-text-secondary)]">{selectedZone.description}</span>}
            </label>
            {text("contact_name", "Recipient name", { required: true })}
            {text("contact_phone", "Contact telephone", { required: true, type: "tel" })}
            {text("city", "City", { required: true })}
            {text("address_line", "Address details", { required: true, span: true, placeholder: "House 14, Agostino Neto Rd" })}
            {text("area", "Area / locality")}
            {text("region", "Region")}
            {text("delivery_instructions", "Delivery instructions", { span: true, placeholder: "Call at security gate" })}
            <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold text-[var(--color-text)] sm:col-span-2">
              <input type="checkbox" checked={form.is_default} onChange={(event) => setForm({ ...form, is_default: event.target.checked })} className="h-4 w-4 accent-[var(--color-accent)]" />
              Use as my default address
            </label>
            <div className="flex flex-wrap gap-2 sm:col-span-2">
              <button disabled={busy || zones.length === 0} className="sd-btn sd-btn--primary">
                <Plus size={16} aria-hidden="true" />
                {busy ? "Saving…" : editingId ? "Save address" : "Add address"}
              </button>
              {editingId !== null && <button type="button" onClick={resetForm} className="sd-btn sd-btn--secondary">Cancel</button>}
            </div>
          </form>
        </section>
      </MotionPage>
    </div>
  );
}
