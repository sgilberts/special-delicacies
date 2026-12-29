import type { ReactNode } from "react";
import { riskLabel, type RiskLevel } from "@/lib/loginDevices";
import { accountKindLabel, accountLabel, riskClassName, type SecurityAccountRef } from "@/components/admin/security/securityAdmin";

/** A secondary line inside a table cell. */
export function CellDetail({ children }: { children: ReactNode }) {
  return <p className="text-xs font-normal text-[var(--color-text-secondary)]">{children}</p>;
}

export function CellTag({ children }: { children: ReactNode }) {
  return (
    <span className="rounded-md bg-[var(--color-surface-secondary)] px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
      {children}
    </span>
  );
}

/** The account a record belongs to, always with its audience. */
export function AccountCell({ account, children }: { account: SecurityAccountRef; children?: ReactNode }) {
  return (
    <div className="inline-flex flex-wrap items-center gap-2 font-semibold text-[var(--color-text)]">
      {accountLabel(account)}
      <CellTag>{accountKindLabel(account)}</CellTag>
      {children}
    </div>
  );
}

export function RiskBadge({ level }: { level: RiskLevel }) {
  return <span className={riskClassName(level)}>{riskLabel(level)} risk</span>;
}
