import { useState } from "react";
import { Check, Copy, TriangleAlert } from "lucide-react";

/**
 * Copies text with the Clipboard API and falls back to a temporary selection
 * for browsers without it. The button only reports success when the copy
 * actually happened.
 */
export async function copyToClipboard(value: string): Promise<boolean> {
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(value);
      return true;
    }
  } catch {
    // fall through to the legacy path
  }

  try {
    const area = document.createElement("textarea");
    area.value = value;
    area.setAttribute("readonly", "");
    area.style.position = "fixed";
    area.style.top = "-1000px";
    area.style.opacity = "0";
    document.body.appendChild(area);
    area.select();
    area.setSelectionRange(0, value.length);
    const copied = document.execCommand("copy");
    document.body.removeChild(area);
    return copied;
  } catch {
    return false;
  }
}

interface Props {
  value: string;
  label?: string;
  className?: string;
}

export default function CopyReference({ value, label = "Copy reference", className = "" }: Props) {
  const [state, setState] = useState<"idle" | "copied" | "failed">("idle");

  async function copy() {
    const ok = await copyToClipboard(value);
    setState(ok ? "copied" : "failed");
    window.setTimeout(() => setState("idle"), 2500);
  }

  return (
    <span className={`inline-flex flex-wrap items-center gap-2 ${className}`}>
      <button
        type="button"
        onClick={() => void copy()}
        className="inline-flex items-center gap-1.5 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-1.5 text-xs font-bold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)]"
        aria-label={`${label} ${value}`}
      >
        {state === "copied" ? <Check size={14} className="text-emerald-600 dark:text-emerald-400" /> : <Copy size={14} />}
        {state === "copied" ? "Copied" : label}
      </button>
      <span role="status" aria-live="polite" className="text-xs font-semibold">
        {state === "copied" && <span className="text-emerald-700 dark:text-emerald-300">Reference copied to your clipboard.</span>}
        {state === "failed" && (
          <span className="inline-flex items-center gap-1 text-[var(--color-danger)]">
            <TriangleAlert size={13} /> Copy failed — select the reference and copy it manually.
          </span>
        )}
      </span>
    </span>
  );
}
