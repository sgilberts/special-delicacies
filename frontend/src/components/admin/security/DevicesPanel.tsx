import { useCallback, useEffect, useState } from "react";
import { Monitor, Search, Smartphone, Tablet } from "lucide-react";
import api from "@/lib/api";
import { formatSecurityMoment } from "@/lib/twoFactor";
import {
  deviceKind,
  deviceStatusLabel,
  locationSummary,
} from "@/lib/loginDevices";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { AccountCell, CellDetail, RiskBadge } from "@/components/admin/security/SecurityCells";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  ipNotice,
  securityErrorMessage,
  type AdminDevice,
  type AdminSecurityEnvelope,
} from "@/components/admin/security/securityAdmin";
import { useSecurityTable } from "@/components/admin/security/useSecurityTable";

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
  const [canViewSensitive, setCanViewSensitive] = useState(false);
  const { meta, listParams, resetPage, applyMeta, serverProps } = useSecurityTable();
  const [query, setQuery] = useState("");
  const [audience, setAudience] = useState("");
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const params: Record<string, string | number> = { ...listParams };
      if (query.trim()) params.q = query.trim();
      if (audience) params.account_type = audience;

      const response = await api.get<AdminSecurityEnvelope<{ devices: AdminDevice[]; can_view_sensitive: boolean }>>(
        "/admin/security/devices",
        { params },
      );
      setDevices(response.data.data.devices ?? []);
      setCanViewSensitive(Boolean(response.data.data.can_view_sensitive));
      applyMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Login devices could not be loaded."));
      setDevices([]);
    } finally {
      setLoading(false);
    }
  }, [applyMeta, audience, listParams, query]);

  useEffect(() => { void load(); }, [load]);

  const columns: DataTableColumn<AdminDevice>[] = [
    {
      key: "device",
      label: "Device",
      cardTitle: true,
      render: (device) => (
        <div className="flex items-center gap-2">
          <span className="grid h-7 w-7 shrink-0 place-items-center rounded-full bg-[var(--color-surface-secondary)] text-[var(--brand-copper)]">
            <DeviceIcon categoryKey={device.category_key} />
          </span>
          <div>
            <p className="font-semibold">{device.label}</p>
            <CellDetail>{device.category} · {device.client_type}</CellDetail>
          </div>
        </div>
      ),
    },
    {
      key: "account",
      label: "Account",
      render: (device) => <AccountCell account={device.account} />,
    },
    {
      key: "os",
      label: "System and browser",
      hideBelow: "lg",
      sortValue: (device) => device.os,
      sortType: "text",
      render: (device) => (
        <div>
          <p>{device.os}{device.os_version ? ` ${device.os_version}` : ""}</p>
          <CellDetail>{device.browser}{device.browser_version ? ` ${device.browser_version}` : ""}</CellDetail>
        </div>
      ),
    },
    {
      key: "location",
      label: "Location and IP",
      hideBelow: "xl",
      render: (device) => (
        <div>
          <p>{locationSummary(device.location)}</p>
          {device.last_ip && <CellDetail>IP {device.last_ip}</CellDetail>}
        </div>
      ),
    },
    {
      key: "first_seen_at",
      label: "First seen",
      hideBelow: "xl",
      sortValue: (device) => device.first_seen_at,
      sortType: "date",
      render: (device) => formatSecurityMoment(device.first_seen_at),
    },
    {
      key: "last_seen_at",
      label: "Last seen",
      sortValue: (device) => device.last_seen_at,
      sortType: "date",
      render: (device) => formatSecurityMoment(device.last_seen_at),
    },
    {
      key: "status",
      label: "Status",
      render: (device) => (
        <div>
          <p>{deviceStatusLabel(device)}</p>
          <CellDetail>
            {device.is_recognized ? "Recognised" : "Not yet recognised"} · {device.active_sessions} active session{device.active_sessions === 1 ? "" : "s"}
          </CellDetail>
        </div>
      ),
    },
    {
      key: "risk",
      label: "Risk",
      render: (device) => <RiskBadge level={device.risk_level} />,
    },
  ];

  return (
    <SecurityTableShell
      title="Recognised devices"
      description="Devices each account has signed in from. A device is recognised by a random account-scoped identifier, never by a browser fingerprint."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      actions={
        <span className="rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] px-2.5 py-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
          {meta ? `${meta.total} device${meta.total === 1 ? "" : "s"}` : "—"}
        </span>
      }
      filters={
        <div className="grid gap-2 border-b border-[var(--color-border)] bg-[var(--color-background)]/40 p-4 sm:grid-cols-2">
          <label className="relative block">
            <span className="sr-only">Search devices</span>
            <Search size={14} className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]" aria-hidden="true" />
            <input
              value={query}
              onChange={(event) => { resetPage(); setQuery(event.target.value); }}
              placeholder="Search device, browser or operating system"
              className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] py-2 pl-9 pr-3 text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
            />
          </label>
          <label className="block">
            <span className="sr-only">Account type</span>
            <select
              value={audience}
              onChange={(event) => { resetPage(); setAudience(event.target.value); }}
              className="w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 py-2 text-sm font-semibold text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--brand-copper)]"
            >
              <option value="">Customers and staff</option>
              <option value="customer">Customers only</option>
              <option value="staff">Staff only</option>
            </select>
          </label>
        </div>
      }
    >
      {error && devices.length === 0 ? null : (
        <DataTable
          columns={columns}
          rows={devices}
          rowKey={(row) => row.id}
          caption="Recognised devices"
          loading={loading}
          emptyLabel={"No recognised devices. Devices appear here once an account signs in from them."}
          server={serverProps(loading)}
          footer={devices.length > 0 ? (
            <p className="text-[11px] text-[var(--color-text-secondary)]">
              {ipNotice(canViewSensitive)} Blocking and unblocking a device is an account-holder action; administrators review the record.
            </p>
          ) : null}
        />
      )}
    </SecurityTableShell>
  );
}
