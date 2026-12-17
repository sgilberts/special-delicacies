import { useCallback, useEffect, useState } from "react";
import { Ban, ShieldCheck } from "lucide-react";
import api from "@/lib/api";
import { formatSecurityMoment } from "@/lib/twoFactor";
import type { PaginationMeta } from "@/lib/loginDevices";
import SecurityTableShell from "@/components/admin/security/SecurityTableShell";
import {
  accountKindLabel,
  accountLabel,
  securityErrorMessage,
  type AdminBlockedDevice,
  type AdminSecurityEnvelope,
} from "@/components/admin/security/securityAdmin";

/**
 * Account-scoped device blocks. Read-only for administrators: the block is
 * created and lifted by the account holder after re-authentication, and it
 * never applies to any other account, browser or network address.
 */
export default function BlockedDevicesPanel() {
  const [blocks, setBlocks] = useState<AdminBlockedDevice[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [page, setPage] = useState(1);
  const [activeOnly, setActiveOnly] = useState(true);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<AdminSecurityEnvelope<{ blocks: AdminBlockedDevice[] }>>(
        "/admin/security/blocked-devices",
        { params: { page, per_page: 20, active_only: activeOnly ? 1 : 0 } },
      );
      setBlocks(response.data.data.blocks ?? []);
      setMeta(response.data.meta ?? null);
    } catch (cause) {
      setError(securityErrorMessage(cause, "Device blocks could not be loaded."));
      setBlocks([]);
    } finally {
      setLoading(false);
    }
  }, [activeOnly, page]);

  useEffect(() => { void load(); }, [load]);

  return (
    <SecurityTableShell
      title="Account device blocks"
      description="Devices an account holder has blocked for their own account. A block ends that device's sessions and refuses its next sign-in for that account only."
      loading={loading}
      error={error}
      onRetry={() => void load()}
      empty={blocks.length === 0}
      emptyTitle={activeOnly ? "No active device blocks" : "No device blocks recorded"}
      emptyHint="An account holder can block a device from their own security page."
      meta={meta}
      page={page}
      onPage={setPage}
      actions={
        <label className="flex items-center gap-2 text-xs font-semibold text-[var(--color-text-secondary)]">
          <input
            type="checkbox"
            checked={activeOnly}
            onChange={(event) => { setPage(1); setActiveOnly(event.target.checked); }}
            className="h-4 w-4 rounded border-[var(--color-border)]"
          />
          Active blocks only
        </label>
      }
    >
      {blocks.map((block) => (
        <article key={block.id} className="p-4 sm:p-5">
          <div className="flex flex-col gap-3 lg:flex-row lg:items-start lg:justify-between">
            <div className="min-w-0 space-y-1">
              <p className="flex flex-wrap items-center gap-2 text-sm font-semibold text-[var(--color-text)]">
                {block.device?.label ?? "Unknown device"}
                <span className="rounded-md bg-[var(--color-surface-secondary)] px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
                  {accountKindLabel(block.account)}
                </span>
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {accountLabel(block.account)}
                {block.device ? ` · ${block.device.category} · ${block.device.os} · ${block.device.browser}` : ""}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                Blocked {formatSecurityMoment(block.blocked_at)}
                {block.blocked_by_type ? ` by ${block.blocked_by_type.replace(/_/g, " ")}` : ""}
                {block.unblocked_at ? ` · lifted ${formatSecurityMoment(block.unblocked_at)}` : ""}
              </p>
              {block.reason && <p className="text-xs text-[var(--color-text-secondary)]">Reason: {block.reason}</p>}
              {block.unblock_reason && <p className="text-xs text-[var(--color-text-secondary)]">Lifted because: {block.unblock_reason}</p>}
            </div>
            <div className="flex shrink-0 items-center gap-2">
              <span className={block.active ? "sd-status sd-status--cancelled" : "sd-status sd-status--completed"}>
                {block.active ? <><Ban size={12} aria-hidden="true" /> Active</> : <><ShieldCheck size={12} aria-hidden="true" /> Lifted</>}
              </span>
            </div>
          </div>
        </article>
      ))}
    </SecurityTableShell>
  );
}
