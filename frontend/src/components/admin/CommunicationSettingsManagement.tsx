import { useCallback, useEffect, useState } from "react";
import { AlertCircle, CheckCircle, LoaderCircle, Mail, MessageSquare, RefreshCw, Save, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import type { ApiResponse } from "@/types/api";
import PasswordInput from "@/components/ui/PasswordInput";
import Tooltip from "@/components/ui/Tooltip";
import { useRestaurantName } from "@/hooks/useRestaurantName";

interface CommunicationSettings {
  recovery_mode: "email" | "sms" | "both" | "auto";
  sms_provider: "arkesel" | "hubtel";
  recovery_otp_expiry_minutes: number;
  email_enabled: boolean;
  smtp_host: string;
  smtp_port: number;
  smtp_encryption: "tls" | "ssl" | "none";
  smtp_username: string;
  smtp_password_configured: boolean;
  mail_from_address: string;
  mail_from_name: string;
  arkesel_enabled: boolean;
  arkesel_api_key_configured: boolean;
  arkesel_sender_id: string;
  arkesel_sandbox: boolean;
  hubtel_enabled: boolean;
  hubtel_client_id_configured: boolean;
  hubtel_client_secret_configured: boolean;
  hubtel_sender_id: string;
  smtp_configured: boolean;
  arkesel_configured: boolean;
  hubtel_configured: boolean;
}

interface DeliveryRow {
  id: number;
  channel: string;
  provider: string;
  purpose: string;
  recipient_reference: string;
  status: string;
  failure_category: string | null;
  provider_reference: string | null;
  created_at: string | null;
}

interface SettingsIndex {
  settings: CommunicationSettings;
  recovery_modes: string[];
  sms_providers: string[];
  deliveries: DeliveryRow[];
}

const emptySettings: CommunicationSettings = {
  recovery_mode: "email",
  sms_provider: "arkesel",
  recovery_otp_expiry_minutes: 15,
  email_enabled: false,
  smtp_host: "",
  smtp_port: 587,
  smtp_encryption: "tls",
  smtp_username: "",
  smtp_password_configured: false,
  mail_from_address: "",
  mail_from_name: "",
  arkesel_enabled: false,
  arkesel_api_key_configured: false,
  arkesel_sender_id: "",
  arkesel_sandbox: false,
  hubtel_enabled: false,
  hubtel_client_id_configured: false,
  hubtel_client_secret_configured: false,
  hubtel_sender_id: "",
  smtp_configured: false,
  arkesel_configured: false,
  hubtel_configured: false,
};

const modeLabels: Record<string, string> = {
  email: "Email only",
  sms: "SMS only",
  both: "Email and SMS",
  auto: "Automatic (verified contact)",
};

const statusStyles: Record<string, string> = {
  accepted: "bg-amber-100 text-amber-800 dark:bg-amber-950/40 dark:text-amber-300",
  delivered: "bg-emerald-100 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300",
  failed: "bg-rose-100 text-rose-800 dark:bg-rose-950/40 dark:text-rose-300",
  unknown: "bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300",
};

export default function CommunicationSettingsManagement() {
  const restaurantName = useRestaurantName();
  const [settings, setSettings] = useState<CommunicationSettings>(emptySettings);
  const [deliveries, setDeliveries] = useState<DeliveryRow[]>([]);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [notice, setNotice] = useState<string | null>(null);
  const [smtpPassword, setSmtpPassword] = useState("");
  const [arkeselKey, setArkeselKey] = useState("");
  const [hubtelClientId, setHubtelClientId] = useState("");
  const [hubtelClientSecret, setHubtelClientSecret] = useState("");
  const [testEmail, setTestEmail] = useState("");
  const [testPhone, setTestPhone] = useState("");
  const [testing, setTesting] = useState<string | null>(null);
  const [testResult, setTestResult] = useState<{ ok: boolean; message: string } | null>(null);

  const load = useCallback(async () => {
    setLoading(true);
    try {
      const response = await api.get<ApiResponse<SettingsIndex>>("/admin/communication-settings");
      if (response.data.success && response.data.data) {
        // The sender name falls back to the live restaurant record, never a hard-coded brand.
        const loaded = response.data.data.settings;
        setSettings({ ...emptySettings, ...loaded, mail_from_name: loaded.mail_from_name || restaurantName });
        setDeliveries(response.data.data.deliveries ?? []);
      }
      setError(null);
    } catch (err: any) {
      setError(err.response?.data?.message || "Communication settings could not be loaded.");
    } finally {
      setLoading(false);
    }
  }, [restaurantName]);

  useEffect(() => { void load(); }, [load]);

  const update = <K extends keyof CommunicationSettings>(key: K, value: CommunicationSettings[K]) =>
    setSettings((current) => ({ ...current, [key]: value }));

  const save = async () => {
    setSaving(true); setError(null); setNotice(null);
    try {
      const payload: Record<string, unknown> = {
        recovery_mode: settings.recovery_mode,
        sms_provider: settings.sms_provider,
        recovery_otp_expiry_minutes: Number(settings.recovery_otp_expiry_minutes) || 15,
        email_enabled: settings.email_enabled,
        smtp_host: settings.smtp_host,
        smtp_port: Number(settings.smtp_port) || 587,
        smtp_encryption: settings.smtp_encryption,
        smtp_username: settings.smtp_username,
        mail_from_address: settings.mail_from_address,
        mail_from_name: settings.mail_from_name,
        arkesel_enabled: settings.arkesel_enabled,
        arkesel_sender_id: settings.arkesel_sender_id,
        arkesel_sandbox: settings.arkesel_sandbox,
        hubtel_enabled: settings.hubtel_enabled,
        hubtel_sender_id: settings.hubtel_sender_id,
      };
      // Secrets are only sent when the administrator types a new value.
      if (smtpPassword) payload.smtp_password = smtpPassword;
      if (arkeselKey) payload.arkesel_api_key = arkeselKey;
      if (hubtelClientId) payload.hubtel_client_id = hubtelClientId;
      if (hubtelClientSecret) payload.hubtel_client_secret = hubtelClientSecret;

      const response = await api.put<ApiResponse<{ settings: CommunicationSettings }>>("/admin/communication-settings", payload);
      if (response.data.success) {
        const saved = response.data.data.settings;
        setSettings({ ...emptySettings, ...saved, mail_from_name: saved.mail_from_name || restaurantName });
        setSmtpPassword(""); setArkeselKey(""); setHubtelClientId(""); setHubtelClientSecret("");
        setNotice(response.data.message ?? "Communication settings saved.");
        void load();
      }
    } catch (err: any) {
      const firstError = Object.values(err.response?.data?.errors ?? {})[0] as string[] | undefined;
      setError(firstError?.[0] || err.response?.data?.message || "Communication settings could not be saved.");
    } finally {
      setSaving(false);
    }
  };

  const runTest = async (kind: "email" | "sms", provider?: string) => {
    setTesting(kind + (provider ?? "")); setTestResult(null); setError(null);
    try {
      if (kind === "email") {
        const response = await api.post<ApiResponse<unknown>>("/admin/communication-settings/test-email", {
          email: testEmail,
          email_enabled: settings.email_enabled,
          smtp_host: settings.smtp_host,
          smtp_port: Number(settings.smtp_port) || 587,
          smtp_encryption: settings.smtp_encryption,
          smtp_username: settings.smtp_username,
          ...(smtpPassword ? { smtp_password: smtpPassword } : {}),
          mail_from_address: settings.mail_from_address,
          mail_from_name: settings.mail_from_name,
        });
        setTestResult({ ok: true, message: response.data.message ?? "Test email accepted." });
      } else {
        const response = await api.post<ApiResponse<{ provider_reference: string | null }>>(
          "/admin/communication-settings/test-sms",
          {
            provider,
            phone: testPhone,
            ...(provider === "arkesel"
              ? {
                  arkesel_enabled: settings.arkesel_enabled,
                  arkesel_sender_id: settings.arkesel_sender_id,
                  arkesel_sandbox: settings.arkesel_sandbox,
                  ...(arkeselKey ? { arkesel_api_key: arkeselKey } : {}),
                }
              : {
                  hubtel_enabled: settings.hubtel_enabled,
                  hubtel_sender_id: settings.hubtel_sender_id,
                  ...(hubtelClientId ? { hubtel_client_id: hubtelClientId } : {}),
                  ...(hubtelClientSecret ? { hubtel_client_secret: hubtelClientSecret } : {}),
                }),
          },
        );
        const reference = response.data.data?.provider_reference;
        setTestResult({ ok: true, message: `${response.data.message ?? "Test SMS accepted."}${reference ? ` Reference: ${reference}.` : ""}` });
      }
      void load();
    } catch (err: any) {
      const firstError = Object.values(err.response?.data?.errors ?? {})[0] as string[] | undefined;
      setTestResult({ ok: false, message: firstError?.[0] || err.response?.data?.message || "The test delivery failed." });
    } finally {
      setTesting(null);
    }
  };

  if (loading) {
    return (
      <div className="p-8 text-center text-[var(--color-text-secondary)]">
        <LoaderCircle size={22} className="mx-auto mb-2 animate-spin text-[var(--brand-copper)]" />
        <p className="text-sm font-medium">Loading recovery delivery settings…</p>
      </div>
    );
  }

  return (
    <div className="space-y-5">
      <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
          <h2 className="text-lg font-bold text-[var(--color-text)] flex items-center gap-2">
            <ShieldCheck size={20} className="text-[var(--brand-copper)]" />
            Password recovery delivery
          </h2>
          <p className="text-xs text-[var(--color-text-secondary)] mt-1">
            Configure the real email and SMS channels used to deliver password-recovery codes.
          </p>
        </div>
        <Tooltip label="Refresh delivery settings">
          <button
            type="button"
            onClick={() => void load()}
            className="p-2 border border-[var(--color-border)] bg-[var(--color-surface)] hover:bg-[var(--color-surface-secondary)] rounded-xl text-[var(--color-text-secondary)] self-start sm:self-auto"
            aria-label="Refresh delivery settings"
            title="Refresh delivery settings"
          >
            <RefreshCw size={16} />
          </button>
        </Tooltip>
      </div>

      {notice && (
        <div className="p-3 rounded-xl bg-emerald-50 dark:bg-emerald-950/30 border border-emerald-200 dark:border-emerald-900/50 flex items-center gap-2">
          <CheckCircle size={18} className="text-emerald-600 dark:text-emerald-400 shrink-0" />
          <p className="text-sm text-emerald-800 dark:text-emerald-300">{notice}</p>
        </div>
      )}
      {error && (
        <div className="p-3 rounded-xl bg-rose-50 dark:bg-rose-950/30 border border-rose-200 dark:border-rose-900/50 flex items-center gap-2">
          <AlertCircle size={18} className="text-rose-600 dark:text-rose-400 shrink-0" />
          <p className="text-sm text-rose-700 dark:text-rose-300">{error}</p>
        </div>
      )}

      {/* Recovery mode */}
      <div className="p-5 rounded-2xl bg-[var(--color-surface)] border border-[var(--color-border)] space-y-4">
        <h3 className="text-sm font-bold text-[var(--color-text)]">Recovery channel policy</h3>
        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Delivery mode</span>
            <select
              value={settings.recovery_mode}
              onChange={(event) => update("recovery_mode", event.target.value as CommunicationSettings["recovery_mode"])}
              className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]"
            >
              {Object.entries(modeLabels).map(([value, label]) => (
                <option key={value} value={value}>{label}</option>
              ))}
            </select>
          </label>
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Preferred SMS provider</span>
            <select
              value={settings.sms_provider}
              onChange={(event) => update("sms_provider", event.target.value as CommunicationSettings["sms_provider"])}
              className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]"
            >
              <option value="arkesel">Arkesel</option>
              <option value="hubtel">Hubtel</option>
            </select>
          </label>
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">OTP expiry (minutes)</span>
            <input
              type="number" min={1} max={60}
              value={settings.recovery_otp_expiry_minutes}
              onChange={(event) => update("recovery_otp_expiry_minutes", Number(event.target.value))}
              className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]"
            />
          </label>
        </div>
        <p className="text-[11px] text-[var(--color-text-secondary)]">
          Automatic mode uses a contact method only when it is verified on the account.
        </p>
      </div>

      {/* Email / SMTP */}
      <div className="p-5 rounded-2xl bg-[var(--color-surface)] border border-[var(--color-border)] space-y-4">
        <div className="flex items-center justify-between gap-3">
          <h3 className="text-sm font-bold text-[var(--color-text)] flex items-center gap-2">
            <Mail size={16} className="text-[var(--brand-copper)]" /> Email (SMTP)
          </h3>
          <label className="inline-flex items-center gap-2 text-xs font-semibold text-[var(--color-text)]">
            <input type="checkbox" checked={settings.email_enabled} onChange={(event) => update("email_enabled", event.target.checked)} className="w-4 h-4 rounded" />
            Enabled
          </label>
        </div>

        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">SMTP host</span>
            <input value={settings.smtp_host} onChange={(event) => update("smtp_host", event.target.value)} placeholder="smtp.example.com" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
          </label>
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">SMTP port</span>
            <input type="number" value={settings.smtp_port} onChange={(event) => update("smtp_port", Number(event.target.value))} className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
          </label>
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Encryption</span>
            <select value={settings.smtp_encryption} onChange={(event) => update("smtp_encryption", event.target.value as CommunicationSettings["smtp_encryption"])} className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]">
              <option value="tls">TLS (STARTTLS)</option>
              <option value="ssl">SSL (implicit)</option>
              <option value="none">None</option>
            </select>
          </label>
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">SMTP username</span>
            <input value={settings.smtp_username} onChange={(event) => update("smtp_username", event.target.value)} autoComplete="off" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
          </label>
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">
              SMTP password {settings.smtp_password_configured && <span className="text-emerald-600 dark:text-emerald-400">(configured)</span>}
            </span>
            <PasswordInput value={smtpPassword} onChange={(event) => setSmtpPassword(event.target.value)} placeholder={settings.smtp_password_configured ? "Leave blank to keep current" : "Enter SMTP password"} autoComplete="new-password" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
          </label>
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Sender email address</span>
            <input type="email" value={settings.mail_from_address} onChange={(event) => update("mail_from_address", event.target.value)} placeholder="hello@specialdelicacies.com" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
          </label>
          <label className="block">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Sender name</span>
            <input value={settings.mail_from_name} onChange={(event) => update("mail_from_name", event.target.value)} className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
          </label>
        </div>

        <div className="flex flex-col sm:flex-row sm:items-end gap-3 pt-2 border-t border-[var(--color-border)]">
          <label className="block flex-1">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Send a test email to</span>
            <input type="email" value={testEmail} onChange={(event) => setTestEmail(event.target.value)} placeholder="admin@example.com" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
          </label>
          <button
            type="button"
            disabled={!testEmail || testing === "email"}
            onClick={() => void runTest("email")}
            className="inline-flex items-center gap-2 px-4 py-2 rounded-xl border border-[var(--color-border)] text-sm font-semibold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] disabled:opacity-50"
          >
            {testing === "email" ? <LoaderCircle size={15} className="animate-spin" /> : <Mail size={15} />}
            Send test email
          </button>
        </div>
      </div>

      {/* SMS providers */}
      <div className="p-5 rounded-2xl bg-[var(--color-surface)] border border-[var(--color-border)] space-y-5">
        <h3 className="text-sm font-bold text-[var(--color-text)] flex items-center gap-2">
          <MessageSquare size={16} className="text-[var(--brand-copper)]" /> SMS providers
        </h3>

        <div className="space-y-3">
          <div className="flex items-center justify-between gap-3">
            <p className="text-sm font-bold text-[var(--color-text)]">Arkesel</p>
            <label className="inline-flex items-center gap-2 text-xs font-semibold text-[var(--color-text)]">
              <input type="checkbox" checked={settings.arkesel_enabled} onChange={(event) => update("arkesel_enabled", event.target.checked)} className="w-4 h-4 rounded" />
              Enabled
            </label>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <label className="block">
              <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">
                API key {settings.arkesel_api_key_configured && <span className="text-emerald-600 dark:text-emerald-400">(configured)</span>}
              </span>
              <PasswordInput value={arkeselKey} onChange={(event) => setArkeselKey(event.target.value)} placeholder={settings.arkesel_api_key_configured ? "Leave blank to keep current" : "Enter Arkesel API key"} autoComplete="new-password" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
            </label>
            <label className="block">
              <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Approved sender ID</span>
              <input value={settings.arkesel_sender_id} onChange={(event) => update("arkesel_sender_id", event.target.value)} placeholder="SpecialDel" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
            </label>
          </div>
          <label className="inline-flex items-center gap-2 text-xs font-semibold text-[var(--color-text)]">
            <input type="checkbox" checked={settings.arkesel_sandbox} onChange={(event) => update("arkesel_sandbox", event.target.checked)} className="w-4 h-4 rounded" />
            Use Arkesel sandbox mode
          </label>
        </div>

        <div className="space-y-3 pt-4 border-t border-[var(--color-border)]">
          <div className="flex items-center justify-between gap-3">
            <p className="text-sm font-bold text-[var(--color-text)]">Hubtel</p>
            <label className="inline-flex items-center gap-2 text-xs font-semibold text-[var(--color-text)]">
              <input type="checkbox" checked={settings.hubtel_enabled} onChange={(event) => update("hubtel_enabled", event.target.checked)} className="w-4 h-4 rounded" />
              Enabled
            </label>
          </div>
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <label className="block">
              <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">
                Client ID {settings.hubtel_client_id_configured && <span className="text-emerald-600 dark:text-emerald-400">(configured)</span>}
              </span>
              <PasswordInput value={hubtelClientId} onChange={(event) => setHubtelClientId(event.target.value)} placeholder={settings.hubtel_client_id_configured ? "Leave blank to keep current" : "Enter Hubtel client ID"} autoComplete="new-password" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
            </label>
            <label className="block">
              <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">
                Client secret {settings.hubtel_client_secret_configured && <span className="text-emerald-600 dark:text-emerald-400">(configured)</span>}
              </span>
              <PasswordInput value={hubtelClientSecret} onChange={(event) => setHubtelClientSecret(event.target.value)} placeholder={settings.hubtel_client_secret_configured ? "Leave blank to keep current" : "Enter Hubtel client secret"} autoComplete="new-password" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
            </label>
            <label className="block sm:col-span-2">
              <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Approved sender ID</span>
              <input value={settings.hubtel_sender_id} onChange={(event) => update("hubtel_sender_id", event.target.value)} placeholder="SpecialDel" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
            </label>
          </div>
        </div>

        <div className="flex flex-col sm:flex-row sm:items-end gap-3 pt-3 border-t border-[var(--color-border)]">
          <label className="block flex-1">
            <span className="block text-xs font-semibold text-[var(--color-text)] mb-1">Send a test SMS to</span>
            <input type="tel" value={testPhone} onChange={(event) => setTestPhone(event.target.value)} placeholder="024 XXX XXXX" className="w-full px-3 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)]" />
          </label>
          <button type="button" disabled={!testPhone || testing === "smsarkesel"} onClick={() => void runTest("sms", "arkesel")} className="inline-flex items-center gap-2 px-3 py-2 rounded-xl border border-[var(--color-border)] text-xs font-semibold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] disabled:opacity-50">
            {testing === "smsarkesel" ? <LoaderCircle size={14} className="animate-spin" /> : <MessageSquare size={14} />}
            Test Arkesel
          </button>
          <button type="button" disabled={!testPhone || testing === "smshubtel"} onClick={() => void runTest("sms", "hubtel")} className="inline-flex items-center gap-2 px-3 py-2 rounded-xl border border-[var(--color-border)] text-xs font-semibold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)] disabled:opacity-50">
            {testing === "smshubtel" ? <LoaderCircle size={14} className="animate-spin" /> : <MessageSquare size={14} />}
            Test Hubtel
          </button>
        </div>

        {testResult && (
          <div className={`p-3 rounded-xl text-sm flex items-start gap-2 ${testResult.ok ? "bg-emerald-50 dark:bg-emerald-950/30 text-emerald-800 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-900/50" : "bg-rose-50 dark:bg-rose-950/30 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-900/50"}`}>
            {testResult.ok ? <CheckCircle size={17} className="mt-0.5 shrink-0" /> : <AlertCircle size={17} className="mt-0.5 shrink-0" />}
            <span>{testResult.message}</span>
          </div>
        )}
      </div>

      <div className="flex items-center justify-end">
        <button type="button" onClick={() => void save()} disabled={saving} className="inline-flex items-center gap-2 px-6 py-2.5 rounded-xl bg-[var(--brand-copper)] text-white font-semibold text-sm disabled:opacity-50">
          {saving ? <LoaderCircle size={16} className="animate-spin" /> : <Save size={16} />}
          {saving ? "Saving…" : "Save delivery settings"}
        </button>
      </div>

      {/* Delivery log */}
      <div className="p-5 rounded-2xl bg-[var(--color-surface)] border border-[var(--color-border)]">
        <h3 className="text-sm font-bold text-[var(--color-text)] mb-1">Recent delivery attempts</h3>
        <p className="text-[11px] text-[var(--color-text-secondary)] mb-3">
          Recipients are masked. Accepted means the provider or SMTP server received the request — it is not proof of inbox or handset delivery.
        </p>
        {deliveries.length === 0 ? (
          <p className="text-sm text-[var(--color-text-secondary)]">No delivery attempts recorded yet.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-xs">
              <thead>
                <tr className="text-left text-[var(--color-text-secondary)] border-b border-[var(--color-border)]">
                  <th className="py-2 pr-3 font-semibold">When</th>
                  <th className="py-2 pr-3 font-semibold">Channel</th>
                  <th className="py-2 pr-3 font-semibold">Provider</th>
                  <th className="py-2 pr-3 font-semibold">Purpose</th>
                  <th className="py-2 pr-3 font-semibold">Recipient</th>
                  <th className="py-2 pr-3 font-semibold">Status</th>
                  <th className="py-2 font-semibold">Provider reference</th>
                </tr>
              </thead>
              <tbody>
                {deliveries.map((row) => (
                  <tr key={row.id} className="border-b border-[var(--color-border)] last:border-0">
                    <td className="py-2 pr-3 text-[var(--color-text-secondary)]">{row.created_at ? new Date(row.created_at).toLocaleString() : "—"}</td>
                    <td className="py-2 pr-3 capitalize">{row.channel}</td>
                    <td className="py-2 pr-3 capitalize">{row.provider}</td>
                    <td className="py-2 pr-3">{row.purpose.replace(/_/g, " ")}</td>
                    <td className="py-2 pr-3 font-mono">{row.recipient_reference}…</td>
                    <td className="py-2 pr-3">
                      <span className={`px-2 py-0.5 rounded-full text-[10px] font-bold uppercase ${statusStyles[row.status] ?? statusStyles.unknown}`}>
                        {row.status}
                      </span>
                      {row.failure_category && <span className="ml-1 text-[10px] text-[var(--color-text-secondary)]">{row.failure_category}</span>}
                    </td>
                    <td className="py-2 font-mono text-[var(--color-text-secondary)]">{row.provider_reference ?? "—"}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}
