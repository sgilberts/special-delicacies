import type { ReactNode } from "react";
import { AlertCircle, CheckCircle2 } from "lucide-react";

/** Inline outcome of a recovery step, in the shared success/danger colours. */
export default function RecoveryAlert({ tone, id, children }: { tone: "success" | "danger"; id?: string; children: ReactNode }) {
  const Icon = tone === "success" ? CheckCircle2 : AlertCircle;
  return (
    <p
      id={id}
      role={tone === "success" ? "status" : "alert"}
      className="flex items-start gap-2 rounded-[var(--radius-md)] p-3 text-sm"
      style={{ color: `var(--color-${tone})`, background: `color-mix(in srgb, var(--color-${tone}) 11%, transparent)` }}
    >
      <Icon size={17} className="mt-0.5 shrink-0" aria-hidden="true" />
      <span>{children}</span>
    </p>
  );
}
