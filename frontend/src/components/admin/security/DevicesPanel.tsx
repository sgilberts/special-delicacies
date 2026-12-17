import { useCallback, useEffect, useState } from "react";
import { Monitor, Search, Smartphone, Tablet } from "lucide-react";
import api from "@/lib/api";
import { formatSecurityMoment } from "@/lib/twoFactor";
import {
  deviceKind,
  deviceStatusLabel,
  locationSummary,
  riskLabel,
  type PaginationMeta,
} from "@/lib/loginDevices";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  accountKindLabel,
  accountLabel,
  ipNotice,
  riskClassName,
  securityErrorMessage,
  type AdminDevice,
  type AdminSecurityEnvelope,
} from "@/components/admin/security/securityAdmin";

function DeviceIcon({ categoryKey }: { categoryKey: string | null }) {
  const kind = deviceKind(categoryKey);
  if (kind === "phone") return <Smartphone size={15} aria-hidden="true" />;
  if (kind === "tablet") return <Tablet size={15} aria-hidden="true" />;
  return <Monitor size={15} aria-hidden="true" />;
}

/**
 * Recognised login devices across every account, read-only. Blocking a device
 * stays with the account holder after re-authentication; an administrator
 * reviews the record and the block history instead.
 */
export default function DevicesPanel() {
  const [devices, setDevices] = useState<AdminDevice[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [canViewSensitive, setCanViewSensitive] = useState(false);
  const [page, setPage] = useState(1);
  const [query, setQuery] = useState("");
  const [audience, setAudience] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { page, per_page: 20 };
      if (query.trim()) params.q = query.trim();
      if (audience) params.account_type = audience;

      const response = await api.get<AdminSecurityEnvelope<{ devices: AdminDevice[]; can_view_sensitive: boolean }>>(
        "/admin/security/devices",
        { params },
      );
      setDevices(response.data.data.devices ?? []);
      setCanViewSensitive(Boolean(response.data.data.can_view_sensitive));
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Login devices could not be loaded."));
      setDevices([]);
    } finally {
      setLoading(false);
    }
  }, [audience, page, query]);

  useEffect(() => { void load(); }, [load]);

  return (
    <SecurityTableShell
      title="Recognised devices"
      description="Devices each account has signed in from. A device is recognised by a random account-scoped identifier, never by a browser fingerprint."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      empty={devices.length === 0}
      emptyTitle="No recognised devices"
      emptyHint="Devices appear here once an account signs in from them."
      meta={meta}
      page={page}
      onPage={setPage}
      actions={
        <span className="rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2.5 py-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
          {meta ? `${meta.total} device${meta.total === 1 ? "" : "s"}` : "—"}
        </span>
      }
    >
      <div className="grid gap-2 border-b border-[var(--color-border)] bg-[var(--color-background)]/40 p-4 sm:grid-cols-2">
        <label className="relative block">
          <span className="sr-only">Search devices</span>
          <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
          <input
            value={query}
            onChange={(event) => { setPage(1); setQuery(event.target.value); }}
            placeholder="Search device, browser or operating system"
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] py-2 pl-9 pr-3 text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          />
        </label>
        <label className="block">
          <span className="sr-only">Account type</span>
          <select
            value={audience}
            onChange={(event) => { setPage(1); setAudience(event.target.value); }}
            className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm font-semibold text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
          >
            <option value="">Customers and staff</option>
            <option value="customer">Customers only</option>
            <option value="staff">Staff only</option>
          </select>
        </label>
      </div>

      {devices.map((device) => (
        <article key={device.id} className="p-4 sm:p-5">
          <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
            <div className="min-w-0 space-y-1">
              <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                <span className="grid h-7 w-7 place-items-center rounded-full bg-[var(--color-surface-secondary)] text-[var(--brand-copper)]">
                  <DeviceIcon categoryKey={device.category_key} />
                </span>
                {device.label}
                <span className="rounded-md bg-[var(--color-surface-secondary)] px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
                  {accountKindLabel(device.account)}
                </span>
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">{accountLabel(device.account)}</p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {device.category} · {device.os}
                {device.os_version ? ` ${device.os_version}` : ""} · {device.browser}
                {device.browser_version ? ` ${device.browser_version}` : ""} · {device.client_type}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {locationSummary(device.location)} · first seen {formatSecurityMoment(device.first_seen_at)} · last seen {formatSecurityMoment(device.last_seen_at)}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {device.is_recognized ? "Recognised" : "Not yet recognised"} · {device.active_sessions} active session{device.active_sessions === 1 ? "" : "s"}
                {device.last_ip ? ` · IP ${device.last_ip}` : ""}
              </p>
            </div>
            <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-col lg:items-end">
              <span className={riskClassName(device.risk_level)}>{riskLabel(device.risk_level)} risk</span>
              <span className="text-[11px] text-[var(--color-text-secondary)]">{deviceStatusLabel(device)}</span>
            </div>
          </div>
        </article>
      ))}

      <p className="p-4 text-[11px] text-[var(--color-text-secondary)]">
        {ipNotice(canViewSensitive)} Blocking and unblocking a device is an account-holder action; administrators review the record.
      </p>
    </SecurityTableShell>
  );
}
