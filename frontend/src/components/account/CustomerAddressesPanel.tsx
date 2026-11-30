import { useCallback, useEffect, useState, type FormEvent } from "react";
import customerApi from "@/lib/customerApi";
import { useConfirm } from "@/components/ui/ConfirmDialog";

type Address = {
  id: number; label: string | null; recipient_name: string; phone: string; address_line: string;
  area: string | null; city: string; region: string | null; delivery_instructions: string | null;
  is_default: boolean; is_active: boolean;
};

const emptyDraft = {
  label: "", recipient_name: "", phone: "", address_line: "", area: "", city: "", region: "",
  delivery_instructions: "", is_default: false, is_active: true,
};

type Draft = typeof emptyDraft;

export default function CustomerAddressesPanel() {
  const confirm = useConfirm();
  const [addresses, setAddresses] = useState<Address[]>([]);
  const [draft, setDraft] = useState<Draft>(emptyDraft);
  const [editingId, setEditingId] = useState<number | null>(null);
  const [showForm, setShowForm] = useState(false);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    try {
      const response = await customerApi.get<{ data: Address[] }>("/customer/addresses");
      setAddresses(response.data.data);
    } catch { setError("Your delivery addresses could not be loaded."); }
    finally { setLoading(false); }
  }, []);

  useEffect(() => { void load(); }, [load]);

  function startCreate() {
    setDraft(emptyDraft); setEditingId(null); setShowForm(true); setMessage(""); setError("");
  }

  function startEdit(address: Address) {
    setDraft({
      label: address.label ?? "", recipient_name: address.recipient_name, phone: address.phone,
      address_line: address.address_line, area: address.area ?? "", city: address.city, region: address.region ?? "",
      delivery_instructions: address.delivery_instructions ?? "", is_default: address.is_default, is_active: address.is_active,
    });
    setEditingId(address.id); setShowForm(true); setMessage(""); setError("");
  }

  async function save(event: FormEvent) {
    event.preventDefault();
    setBusy(true); setMessage(""); setError("");
    try {
      if (editingId) {
        await customerApi.patch(`/customer/addresses/${editingId}`, draft);
        setMessage("Address updated.");
      } else {
        await customerApi.post("/customer/addresses", draft);
        setMessage("Address saved.");
      }
      setShowForm(false); setEditingId(null); setDraft(emptyDraft);
      await load();
    } catch (cause) {
      const response = (cause as { response?: { data?: { message?: string } } }).response;
      setError(response?.data?.message ?? "Check the required fields and try again.");
    } finally { setBusy(false); }
  }

  async function makeDefault(address: Address) {
    setBusy(true); setMessage(""); setError("");
    try {
      await customerApi.patch(`/customer/addresses/${address.id}`, { is_default: true });
      setMessage("Default delivery address updated."); await load();
    } catch { setError("The default address could not be changed."); }
    finally { setBusy(false); }
  }

  async function remove(address: Address) {
    const ok = await confirm({
      title: "Remove this address",
      message: `Remove ${address.label ? `${address.label} — ` : ""}${address.recipient_name}, ${address.address_line}?`,
      confirmLabel: "Remove address",
      tone: "danger",
    });
    if (!ok) return;
    setBusy(true); setMessage(""); setError("");
    try {
      await customerApi.delete(`/customer/addresses/${address.id}`);
      setMessage("Address removed."); await load();
    } catch { setError("The address could not be removed."); }
    finally { setBusy(false); }
  }

  const input = (key: keyof Draft, label: string, type = "text", required = false) => <label className="block text-sm font-semibold">{label}
    <input required={required} type={type} value={draft[key] as string} onChange={event => setDraft({ ...draft, [key]: event.target.value })} className="mt-1 min-h-11 w-full rounded-lg border bg-[var(--color-input-background)] px-3 font-normal" style={{ borderColor: "var(--color-border)" }} />
  </label>;

  return <section className="mb-8 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div>
        <h2 className="text-xl font-bold">Delivery addresses</h2>
        <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Saved addresses are private to your account and can be used for your delivery orders.</p>
      </div>
      {!showForm && <button onClick={startCreate} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white">Add address</button>}
    </div>
    {message && <p role="status" className="mt-3 rounded-lg bg-[var(--color-success)]/10 p-3 text-sm">{message}</p>}
    {error && <p role="alert" className="mt-3 rounded-lg bg-[var(--color-danger)]/10 p-3 text-sm text-[var(--color-danger)]">{error}</p>}
    {loading ? <p role="status" className="mt-3 text-sm text-[var(--color-text-secondary)]">Loading addresses…</p>
      : addresses.length === 0 ? <p className="mt-3 text-sm text-[var(--color-text-secondary)]">No saved addresses yet.</p>
      : <div className="mt-4 space-y-3">{addresses.map(address => <article key={address.id} className="rounded-xl border p-4" style={{ borderColor: "var(--color-border)" }}>
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div>
            <p className="font-semibold">{address.label || "Address"}{address.is_default && <span className="ml-2 rounded-full bg-[var(--color-accent)]/10 px-2 py-0.5 text-xs font-bold uppercase tracking-wide text-[var(--color-accent)]">Default</span>}{!address.is_active && <span className="ml-2 text-xs font-semibold text-[var(--color-text-secondary)]">Inactive</span>}</p>
            <p className="text-sm text-[var(--color-text-secondary)]">{address.recipient_name} · {address.phone}</p>
            <p className="mt-1 text-sm">{[address.address_line, address.area, address.city, address.region].filter(Boolean).join(", ")}</p>
            {address.delivery_instructions && <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{address.delivery_instructions}</p>}
          </div>
          <div className="flex flex-wrap gap-2">
            {!address.is_default && address.is_active && <button disabled={busy} onClick={() => void makeDefault(address)} className="min-h-10 rounded-lg border px-3 text-sm font-semibold disabled:opacity-60" style={{ borderColor: "var(--color-border)" }}>Set as default</button>}
            <button disabled={busy} onClick={() => startEdit(address)} className="min-h-10 rounded-lg border px-3 text-sm font-semibold disabled:opacity-60" style={{ borderColor: "var(--color-border)" }}>Edit</button>
            <button disabled={busy} onClick={() => void remove(address)} className="min-h-10 rounded-lg border px-3 text-sm font-semibold text-[var(--color-danger)] disabled:opacity-60" style={{ borderColor: "var(--color-border)" }}>Remove</button>
          </div>
        </div>
      </article>)}</div>}
    {showForm && <form onSubmit={save} className="mt-5 grid gap-4 rounded-xl border p-4 sm:grid-cols-2" style={{ borderColor: "var(--color-border)" }}>
      <h3 className="text-base font-bold sm:col-span-2">{editingId ? "Edit address" : "New address"}</h3>
      {input("label", "Label (for example Home or Office)")}
      {input("recipient_name", "Recipient name", "text", true)}
      {input("phone", "Contact telephone", "tel", true)}
      {input("city", "City", "text", true)}
      {input("area", "Area or locality")}
      {input("region", "Region")}
      <label className="block text-sm font-semibold sm:col-span-2">Address details
        <textarea required rows={2} value={draft.address_line} onChange={event => setDraft({ ...draft, address_line: event.target.value })} className="mt-1 w-full rounded-lg border bg-[var(--color-input-background)] p-3 font-normal" style={{ borderColor: "var(--color-border)" }} />
      </label>
      <label className="block text-sm font-semibold sm:col-span-2">Delivery instructions
        <textarea rows={2} value={draft.delivery_instructions} onChange={event => setDraft({ ...draft, delivery_instructions: event.target.value })} className="mt-1 w-full rounded-lg border bg-[var(--color-input-background)] p-3 font-normal" style={{ borderColor: "var(--color-border)" }} />
      </label>
      <label className="flex min-h-11 items-center gap-2 text-sm font-semibold"><input type="checkbox" checked={draft.is_default} onChange={event => setDraft({ ...draft, is_default: event.target.checked })} />Use as my default address</label>
      <label className="flex min-h-11 items-center gap-2 text-sm font-semibold"><input type="checkbox" checked={draft.is_active} onChange={event => setDraft({ ...draft, is_active: event.target.checked })} />Address is active</label>
      <div className="flex flex-wrap gap-2 sm:col-span-2">
        <button disabled={busy} className="min-h-11 rounded-xl bg-[var(--color-accent)] px-4 font-bold text-white disabled:opacity-60">{busy ? "Saving…" : "Save address"}</button>
        <button type="button" onClick={() => { setShowForm(false); setEditingId(null); }} className="min-h-11 rounded-xl border px-4 font-semibold" style={{ borderColor: "var(--color-border)" }}>Cancel</button>
      </div>
    </form>}
  </section>;
}
