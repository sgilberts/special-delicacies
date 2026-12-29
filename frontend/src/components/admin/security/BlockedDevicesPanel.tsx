import { useCallback, useEffect, useState } from "react";
import { Ban, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import { formatSecurityMoment } from "@/lib/twoFactor";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { AccountCell, CellDetail } from "@/components/admin/security/SecurityCells";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  securityErrorMessage,
  type AdminBlockedDevice,
  type AdminSecurityEnvelope,
} from "@/components/admin/security/securityAdmin";
import { useSecurityTable } from "@/components/admin/security/useSecurityTable";

/**
 * Account-scoped device blocks. Read-only for administrators: the block is
 * created and lifted by the account holder after re-authentication, and it
 * never applies to any other account, browser or network address.
 */
export default function BlockedDevicesPanel() {
  const [blocks, setBlocks] = useState<AdminBlockedDevice[]>([]);
  const { listParams, resetPage, applyMeta, serverProps } = useSecurityTable();
  const [activeOnly, setActiveOnly] = useState(true);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<AdminSecurityEnvelope<{ blocks: AdminBlockedDevice[] }>>(
        "/admin/security/blocked-devices",
        { params: { ...listParams, active_only: activeOnly ? 1 : 0 } },
      );
      setBlocks(response.data.data.blocks ?? []);
      applyMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Device blocks could not be loaded."));
      setBlocks([]);
    } finally {
      setLoading(false);
    }
  }, [activeOnly, applyMeta, listParams]);

  useEffect(() => { void load(); }, [load]);

  const columns: DataTableColumn<AdminBlockedDevice>[] = [
    {
      key: "device",
      label: "Device",
      cardTitle: true,
      render: (block) => (
        <div>
          <p className="font-semibold">{block.device?.label ?? "Unknown device"}</p>
          {block.device && <CellDetail>{block.device.category} · {block.device.os} · {block.device.browser}</CellDetail>}
        </div>
      ),
    },
    {
      key: "account",
      label: "Account",
      render: (block) => <AccountCell account={block.account} />,
    },
    {
      key: "blocked_at",
      label: "Blocked",
      sortValue: (block) => block.blocked_at,
      sortType: "date",
      render: (block) => (
        <div>
          <p>{formatSecurityMoment(block.blocked_at)}</p>
          {block.blocked_by_type && <CellDetail>by {block.blocked_by_type.replace(/_/g, " ")}</CellDetail>}
        </div>
      ),
    },
    {
      key: "reason",
      label: "Reason",
      hideBelow: "lg",
      render: (block) => (
        <div>
          <p>{block.reason || "—"}</p>
          {block.unblock_reason && <CellDetail>Lifted because: {block.unblock_reason}</CellDetail>}
        </div>
      ),
    },
    {
      key: "status",
      label: "Status",
      sortValue: (block) => (block.active ? "Active" : "Lifted"),
      sortType: "status",
      render: (block) => (
        <div className="space-y-1">
          <span className={block.active ? "sd-status sd-status--cancelled" : "sd-status sd-status--completed"}>
            {block.active ? <><Ban size={12} aria-hidden="true" /> Active</> : <><ShieldCheck size={12} aria-hidden="true" /> Lifted</>}
          </span>
          {block.unblocked_at && <CellDetail>lifted {formatSecurityMoment(block.unblocked_at)}</CellDetail>}
        </div>
      ),
    },
  ];

  return (
    <SecurityTableShell
      title="Account device blocks"
      description="Devices an account holder has blocked for their own account. A block ends that device's sessions and refuses its next sign-in for that account only."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      actions={
        <label className="flex items-center gap-2 text-xs font-semibold text-[var(--color-text-secondary)]">
          <input
            type="checkbox"
            checked={activeOnly}
            onChange={(event) => { resetPage(); setActiveOnly(event.target.checked); }}
            className="h-4 w-4 rounded border-[var(--color-border)]"
          />
          Active blocks only
        </label>
      }
    >
      {error && blocks.length === 0 ? null : (
        <DataTable
          columns={columns}
          rows={blocks}
          rowKey={(row) => row.id}
          caption="Account device blocks"
          loading={loading}
          emptyLabel={`${activeOnly ? "No active device blocks" : "No device blocks recorded"}. An account holder can block a device from their own security page.`}
          server={serverProps(loading)}
        />
      )}
    </SecurityTableShell>
  );
}
