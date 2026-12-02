import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowLeft, MapPin, Plus } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { useConfirm } from "@/components/ui/ConfirmDialog";

type Address = {
  id: number;
  label: string;
  contact_name: string;
  contact_phone: string;
  address_line: string;
  area: string | null;
  city: string;
  region: string | null;
  delivery_instructions: string | null;
  is_default: boolean;
  is_active: boolean;
};

type AddressForm = {
  label: string;
  contact_name: string;
  contact_phone: string;
  address_line: string;
  area: string;
  city: string;
  region: string;
  delivery_instructions: string;
  is_default: boolean;
};

type TextField = Exclude<keyof AddressForm, "is_default">;

const emptyForm: AddressForm = {
  label: "",
  contact_name: "",
  contact_phone: "",
  address_line: "",
  area: "",
  city: "",
  region: "",
  delivery_instructions: "",
  is_default: false,
};

export default function CustomerAddressesPage() {
  const confirm = useConfirm();
  const [addresses, setAddresses] = useState<Address[]>([]);
  const [form, setForm] = useState<AddressForm>(emptyForm);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");

  async function refresh() {
    setLoading(true);
    try {
      const response = await customerApi.get<{ data: Address[] }>("/customer/addresses");
      setAddresses(response.data.data);
    } catch {
      setError("We could not load your saved addresses.");
    } finally {
      setLoading(false);
    }
  }

  useEffect(() => { void refresh(); }, []);

  function edit(address: Address) {
    setEditingId(address.id);
    setError("");
    setNotice("");
    setForm({
      label: address.label,
      contact_name: address.contact_name,
      contact_phone: address.contact_phone,
      address_line: address.address_line,
      area: address.area ?? "",
      city: address.city,
      region: address.region ?? "",
      delivery_instructions: address.delivery_instructions ?? "",
      is_default: address.is_default,
    });
  }

  function resetForm() {
    setEditingId(null);
    setForm(emptyForm);
  }

  async function save(event: FormEvent) {
    event.preventDefault();
    setError("");
    setNotice("");
    setBusy(true);
    const payload = {
      ...form,
      area: form.area || null,
      region: form.region || null,
      delivery_instructions: form.delivery_instructions || null,
    };
    try {
      if (editingId) await customerApi.patch(`/customer/addresses/${editingId}`, payload);
      else await customerApi.post("/customer/addresses", payload);
      resetForm();
      setNotice(editingId ? "Address updated." : "Address saved.");
      await refresh();
    } catch {
      setError("The address could not be saved. Check the required fields and try again.");
    } finally {
      setBusy(false);
    }
  }

  async function makeDefault(address: Address) {
    setError("");
    setNotice("");
    try {
      await customerApi.post(`/customer/addresses/${address.id}/default`);
      setNotice(`${address.label} is now your default address.`);
      await refresh();
    } catch {
      setError("The default address could not be changed.");
    }
  }

  async function remove(address: Address) {
    const confirmed = await confirm({
      title: "Delete this address?",
      message: `${address.label} will be removed from your address book.`,
      confirmLabel: "Delete address",
      tone: "danger",
    });
    if (!confirmed) return;
    setError("");
    setNotice("");
    try {
      await customerApi.delete(`/customer/addresses/${address.id}`);
      if (editingId === address.id) resetForm();
      setNotice("Address removed.");
      await refresh();
    } catch {
      setError("This address could not be deleted.");
    }
  }

  async function toggleActive(address: Address) {
    setError("");
    setNotice("");
    try {
      await customerApi.patch(`/customer/addresses/${address.id}`, { is_active: !address.is_active });
      setNotice(address.is_active ? "Address deactivated." : "Address activated.");
      await refresh();
    } catch {
      setError("This address could not be updated.");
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

  const longText = (key: TextField, label: string) => (
    <label className="sd-field sm:col-span-2">
      <span className="sd-field-label">{label}</span>
      <textarea
        rows={2}
        value={form[key]}
        onChange={(event) => setForm({ ...form, [key]: event.target.value })}
        className="sd-textarea"
      />
    </label>
  );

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

      <div className="sd-container grid gap-8 py-8 sm:py-10">
        {notice && <p role="status" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-success)_12%,transparent)] p-3 text-sm text-[var(--color-success)]">{notice}</p>}
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}

        <section aria-labelledby="address-list-heading">
          <h2 id="address-list-heading" className="sd-eyebrow mb-3">Your addresses</h2>
          {loading ? (
            <p className="text-sm text-[var(--color-text-secondary)]">Loading your addresses…</p>
          ) : addresses.length === 0 ? (
            <p className="sd-panel text-sm text-[var(--color-text-secondary)]">You have not saved an address yet.</p>
          ) : (
            <div className="grid gap-3 sm:grid-cols-2">
              {addresses.map((address) => (
                <article key={address.id} className="sd-card flex flex-col gap-2 p-4 sm:p-5">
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
                  </p>
                  {address.delivery_instructions && <p className="sd-body text-[var(--color-text-secondary)]">Note: {address.delivery_instructions}</p>}
                  <div className="mt-auto flex flex-wrap gap-2 pt-3">
                    <button type="button" onClick={() => edit(address)} className="sd-btn sd-btn--secondary sd-btn--sm">Edit</button>
                    {!address.is_default && <button type="button" onClick={() => void makeDefault(address)} className="sd-btn sd-btn--ghost sd-btn--sm">Set default</button>}
                    <button type="button" onClick={() => void toggleActive(address)} className="sd-btn sd-btn--ghost sd-btn--sm">{address.is_active ? "Deactivate" : "Activate"}</button>
                    <button type="button" onClick={() => void remove(address)} className="sd-btn sd-btn--ghost sd-btn--sm text-[var(--color-danger)]">Delete</button>
                  </div>
                </article>
              ))}
            </div>
          )}
        </section>

        <section className="sd-panel">
          <h2 className="sd-headline-md">{editingId ? "Edit address" : "Add an address"}</h2>
          <p className="sd-body mt-1 text-[var(--color-text-secondary)]">Your first address becomes the default automatically.</p>
          <form onSubmit={save} className="mt-5 grid gap-4 sm:grid-cols-2">
            {text("label", "Label", { required: true, placeholder: "Home, Office…" })}
            {text("contact_name", "Recipient name", { required: true })}
            {text("contact_phone", "Contact telephone", { required: true, type: "tel" })}
            {text("city", "City", { required: true })}
            {text("address_line", "Address details", { required: true, span: true })}
            {text("area", "Area / locality")}
            {text("region", "Region")}
            {longText("delivery_instructions", "Delivery instructions")}
            <label className="flex min-h-11 cursor-pointer items-center gap-2 text-sm font-semibold text-[var(--color-text)] sm:col-span-2">
              <input type="checkbox" checked={form.is_default} onChange={(event) => setForm({ ...form, is_default: event.target.checked })} className="h-4 w-4 accent-[var(--color-accent)]" />
              Use as my default address
            </label>
            <div className="flex flex-wrap gap-2 sm:col-span-2">
              <button disabled={busy} className="sd-btn sd-btn--primary">
                <Plus size={16} aria-hidden="true" />
                {busy ? "Saving…" : editingId ? "Save address" : "Add address"}
              </button>
              {editingId !== null && <button type="button" onClick={resetForm} className="sd-btn sd-btn--secondary">Cancel</button>}
            </div>
          </form>
        </section>
      </div>
    </div>
  );
}
