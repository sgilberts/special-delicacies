import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import customerApi from "@/lib/customerApi";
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
    <label className={`block text-sm font-semibold ${options.span ? "sm:col-span-2" : ""}`}>
      {label}
      <input
        required={options.required}
        type={options.type ?? "text"}
        value={form[key]}
        placeholder={options.placeholder}
        onChange={(event) => setForm({ ...form, [key]: event.target.value })}
        className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3 font-normal"
        style={{ borderColor: "var(--color-border)" }}
      />
    </label>
  );

  const longText = (key: TextField, label: string) => (
    <label className="block text-sm font-semibold sm:col-span-2">
      {label}
      <textarea
        rows={2}
        value={form[key]}
        onChange={(event) => setForm({ ...form, [key]: event.target.value })}
        className="mt-1 w-full rounded-lg border bg-[var(--color-input-background)] p-3 font-normal"
        style={{ borderColor: "var(--color-border)" }}
      />
    </label>
  );

  return (
    <div className="mx-auto max-w-5xl space-y-8 px-4 py-8 sm:px-6">
      <div>
        <Link to="/account" className="text-sm font-semibold text-[var(--color-accent)]">← Your account</Link>
        <h1 className="mt-2 text-2xl font-bold">Delivery addresses</h1>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Saved addresses belong to your customer account. They are never shared with organisations, memberships or staff records.</p>
      </div>

      {notice && <p role="status" className="rounded-lg bg-[var(--color-success)]/10 p-3 text-sm">{notice}</p>}
      {error && <p role="alert" className="rounded-lg bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}

      <section className="space-y-3">
        <h2 className="text-lg font-bold">Your addresses</h2>
        {loading ? (
          <p className="text-sm text-[var(--color-text-secondary)]">Loading your addresses…</p>
        ) : addresses.length === 0 ? (
          <p className="rounded-xl border p-4 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>You have not saved an address yet.</p>
        ) : (
          <div className="grid gap-3 sm:grid-cols-2">
            {addresses.map((address) => (
              <article key={address.id} className="flex flex-col gap-2 rounded-xl border bg-[var(--color-surface)] p-4" style={{ borderColor: "var(--color-border)" }}>
                <div className="flex flex-wrap items-center gap-2">
                  <h3 className="font-bold">{address.label}</h3>
                  {address.is_default && <span className="rounded-full bg-[var(--color-accent)]/10 px-2 py-1 text-xs font-bold text-[var(--color-accent)]">Default</span>}
                  {!address.is_active && <span className="rounded-full bg-[var(--color-border)]/40 px-2 py-1 text-xs font-semibold">Inactive</span>}
                </div>
                <p className="text-sm font-semibold">{address.contact_name} · {address.contact_phone}</p>
                <p className="text-sm text-[var(--color-text-secondary)]">
                  {address.address_line}
                  {address.area ? `, ${address.area}` : ""}, {address.city}
                  {address.region ? `, ${address.region}` : ""}
                </p>
                {address.delivery_instructions && <p className="text-sm text-[var(--color-text-secondary)]">Note: {address.delivery_instructions}</p>}
                <div className="mt-auto flex flex-wrap gap-2 pt-2">
                  <button type="button" onClick={() => edit(address)} className="min-h-10 rounded-lg border px-3 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>Edit</button>
                  {!address.is_default && <button type="button" onClick={() => void makeDefault(address)} className="min-h-10 rounded-lg border px-3 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>Set default</button>}
                  <button type="button" onClick={() => void toggleActive(address)} className="min-h-10 rounded-lg border px-3 text-sm font-semibold" style={{ borderColor: "var(--color-border)" }}>{address.is_active ? "Deactivate" : "Activate"}</button>
                  <button type="button" onClick={() => void remove(address)} className="min-h-10 rounded-lg border px-3 text-sm font-semibold text-[var(--color-danger)]" style={{ borderColor: "var(--color-border)" }}>Delete</button>
                </div>
              </article>
            ))}
          </div>
        )}
      </section>

      <section className="rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
        <h2 className="text-lg font-bold">{editingId ? "Edit address" : "Add an address"}</h2>
        <p className="mb-4 mt-1 text-sm text-[var(--color-text-secondary)]">Your first address becomes the default automatically.</p>
        <form onSubmit={save} className="grid gap-4 sm:grid-cols-2">
          {text("label", "Label", { required: true, placeholder: "Home, Office…" })}
          {text("contact_name", "Recipient name", { required: true })}
          {text("contact_phone", "Contact telephone", { required: true, type: "tel" })}
          {text("city", "City", { required: true })}
          {text("address_line", "Address details", { required: true, span: true })}
          {text("area", "Area / locality")}
          {text("region", "Region")}
          {longText("delivery_instructions", "Delivery instructions")}
          <label className="flex min-h-11 items-center gap-2 text-sm font-semibold sm:col-span-2">
            <input type="checkbox" checked={form.is_default} onChange={(event) => setForm({ ...form, is_default: event.target.checked })} />
            Use as my default address
          </label>
          <div className="flex flex-wrap gap-2 sm:col-span-2">
            <button disabled={busy} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 font-bold text-white disabled:opacity-60">{busy ? "Saving…" : editingId ? "Save address" : "Add address"}</button>
            {editingId !== null && <button type="button" onClick={resetForm} className="min-h-11 rounded-xl border px-4 font-semibold" style={{ borderColor: "var(--color-border)" }}>Cancel</button>}
          </div>
        </form>
      </section>
    </div>
  );
}
