import { useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import { profileSaveFailure } from "@/lib/profileErrors";
import { useAuth } from "@/app/providers/useAuth";
import PhoneTakenDialog from "@/components/account/PhoneTakenDialog";
import AccountSecurityPanel from "@/components/account/AccountSecurityPanel";
import TwoFactorSecurityPanel from "@/components/account/TwoFactorSecurityPanel";
import PasskeySecurityPanel from "@/components/account/PasskeySecurityPanel";
import { Field, PageHeader, Panel, buttonPrimary, inputClass } from "@/components/inventory/InventoryUi";

export default function AdminProfilePage() {
  const { user, refreshUser } = useAuth();
  const [name, setName] = useState(user?.name || "");
  const [phone, setPhone] = useState(user?.phone || "");
  const [saving, setSaving] = useState(false);
  const [notice, setNotice] = useState("");
  const [error, setError] = useState("");
  const [phoneTaken, setPhoneTaken] = useState(false);

  const save = async (e: FormEvent) => {
    e.preventDefault();
    setSaving(true);
    setNotice("");
    setError("");
    try {
      const response = await api.post<{ data: { name: string; phone: string | null } }>("/auth/profile", { name, phone });
      setName(response.data.data.name);
      setPhone(response.data.data.phone ?? "");
      await refreshUser();
      setNotice("Profile details saved.");
    } catch (cause) {
      const failure = profileSaveFailure(cause, "Your profile was not saved. Check your connection and try again.");
      if (failure.phoneTaken) setPhoneTaken(true);
      else setError(failure.message);
    } finally {
      setSaving(false);
    }
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="My Profile"
        subtitle="Manage your staff display details and contact verification status."
        actions={
          <Link to="/admin/profile/security" className="sd-btn sd-btn--secondary sd-btn--sm">
            Login &amp; security
          </Link>
        }
      />
      <div className="grid gap-6 lg:grid-cols-2">
        <Panel>
          <h2 className="font-display text-lg font-bold text-[var(--color-text)]">Staff Account</h2>
          {notice && (
            <p className="mt-3 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 px-4 py-2.5 text-sm font-medium text-emerald-700 dark:text-emerald-300">
              {notice}
            </p>
          )}
          {error && <p role="alert" className="mt-3 rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-3 text-sm text-[var(--color-danger)]">{error}</p>}
          <form onSubmit={save} className="mt-4 space-y-4">
            <Field label="Full Name">
              <input value={name} onChange={(e) => setName(e.target.value)} className={inputClass} />
            </Field>
            <Field label="Phone">
              <input value={phone} onChange={(e) => setPhone(e.target.value)} className={inputClass} />
            </Field>
            <Field label="Email">
              <input disabled value={user?.email || ""} className={`${inputClass} opacity-60`} />
            </Field>
            <button type="submit" disabled={saving} className={buttonPrimary}>
              {saving ? "Saving..." : "Update Profile"}
            </button>
          </form>
        </Panel>

        <AccountSecurityPanel
          accountType="staff"
          email={user?.email}
          phone={user?.phone}
          emailVerifiedAt={user?.email_verified_at}
          phoneVerifiedAt={user?.phone_verified_at}
          onVerified={() => { void refreshUser(); }}
        />

        <TwoFactorSecurityPanel accountType="staff" />

        <div className="lg:col-span-2">
          <PasskeySecurityPanel accountType="staff" />
        </div>
      </div>
      {phoneTaken && <PhoneTakenDialog onClose={() => setPhoneTaken(false)} />}
    </div>
  );
}
