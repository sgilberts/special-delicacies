import { useEffect, useState, type FormEvent } from "react";
import api from "@/lib/api";
import { Field, PageHeader, Panel, buttonPrimary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminSettingsPage() {
  const [form, setForm] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [saved, setSaved] = useState(false);

  useEffect(() => {
    api.get<{ data: Record<string, unknown> }>("/admin/settings").then((res) => {
      const d = res.data.data || {};
      setForm({
        restaurant_name: String(d.restaurant_name || ""),
        tagline: String(d.tagline || ""),
        contact_email: String(d.contact_email || ""),
        contact_phone: String(d.contact_phone || ""),
        address: String(d.address || ""),
        currency_code: String(d.currency_code || "GHS"),
      });
    });
  }, []);

  const submit = async (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setSaved(false);
    try {
      await api.put("/admin/settings", form);
      setSaved(true);
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader title="Restaurant Settings" subtitle="Update public contact details, currency settings, and operating brand copy." />
      <Panel>
        {saved && (
          <p className="mb-4 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-3 text-sm font-medium text-emerald-700 dark:text-emerald-300">
            Settings saved.
          </p>
        )}
        <form onSubmit={submit} className="grid gap-4 sm:grid-cols-2">
          <Field label="Restaurant Name">
            <input value={form.restaurant_name || ""} onChange={(e) => setForm((p) => ({ ...p, restaurant_name: e.target.value }))} className={inputClass} />
          </Field>
          <Field label="Tagline">
            <input value={form.tagline || ""} onChange={(e) => setForm((p) => ({ ...p, tagline: e.target.value }))} className={inputClass} />
          </Field>
          <Field label="Contact Email">
            <input value={form.contact_email || ""} onChange={(e) => setForm((p) => ({ ...p, contact_email: e.target.value }))} className={inputClass} />
          </Field>
          <Field label="Contact Phone">
            <input value={form.contact_phone || ""} onChange={(e) => setForm((p) => ({ ...p, contact_phone: e.target.value }))} className={inputClass} />
          </Field>
          <Field label="Location Address">
            <input value={form.address || ""} onChange={(e) => setForm((p) => ({ ...p, address: e.target.value }))} className={inputClass} />
          </Field>
          <Field label="Currency Code">
            <input value={form.currency_code || ""} onChange={(e) => setForm((p) => ({ ...p, currency_code: e.target.value }))} className={inputClass} />
          </Field>
          <div className="sm:col-span-2">
            <button type="submit" disabled={saving} className={buttonPrimary}>
              {saving ? "Saving..." : "Save Restaurant Settings"}
            </button>
          </div>
        </form>
      </Panel>
    </div>
  );
}
