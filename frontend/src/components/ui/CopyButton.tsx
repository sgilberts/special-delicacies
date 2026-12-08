import { useState } from "react";
import { Check, Copy, TriangleAlert } from "lucide-react";

type CopyState = "idle" | "copied" | "error";

/**
 * Copies a reference using the Clipboard API, with a hidden-textarea fallback
 * for older browsers. Never reports success when the copy actually failed.
 */
export default function CopyButton({
  value,
  label = "Copy reference",
  copiedLabel = "Copied",
  className = "",
}: {
  value: string;
  label?: string;
  copiedLabel?: string;
  className?: string;
}) {
  const [state, setState] = useState<CopyState>("idle");

  async function copy() {
    try {
      if (navigator.clipboard && window.isSecureContext) {
        await navigator.clipboard.writeText(value);
      } else {
        const textarea = document.createElement("textarea");
        textarea.value = value;
        textarea.setAttribute("readonly", "");
        textarea.style.position = "fixed";
        textarea.style.opacity = "0";
        document.body.appendChild(textarea);
        textarea.select();
        const copied = document.execCommand("copy");
        document.body.removeChild(textarea);
        if (!copied) throw new Error("Copy command was rejected");
      }
      setState("copied");
      window.setTimeout(() => setState("idle"), 2200);
    } catch {
      setState("error");
      window.setTimeout(() => setState("idle"), 3000);
    }
  }

  return (
    <button
      type="button"
      onClick={() => void copy()}
      className={`inline-flex items-center gap-1.5 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] px-3 py-1.5 text-xs font-bold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] ${className}`}
      aria-label={`${label}: ${value}`}
    >
      {state === "copied" ? (
        <Check size={14} className="text-emerald-600 dark:text-emerald-400" />
      ) : state === "error" ? (
        <TriangleAlert size={14} className="text-rose-600 dark:text-rose-400" />
      ) : (
        <Copy size={14} />
      )}
      <span aria-live="polite">
        {state === "copied" ? copiedLabel : state === "error" ? "Copy failed" : label}
      </span>
    </button>
  );
}
