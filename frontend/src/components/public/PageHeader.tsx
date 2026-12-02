import type { ReactNode } from "react";

interface PageHeaderProps {
  /** Small uppercase label shown above the headline. */
  eyebrow: string;
  title: string;
  subtitle?: string;
  align?: "center" | "start";
  /** Optional actions rendered under the subtitle (buttons / links). */
  actions?: ReactNode;
}

/**
 * Stitch page header: eyebrow + display headline + supporting copy.
 * Mobile-first spacing comes from `.sd-section-tight`.
 */
export default function PageHeader({
  eyebrow,
  title,
  subtitle,
  align = "center",
  actions,
}: PageHeaderProps) {
  const centered = align === "center";

  return (
    <header className="border-b border-[var(--color-border)] bg-[var(--color-surface)]">
      <div className={`sd-container sd-section-tight ${centered ? "text-center" : ""}`}>
        <span className="sd-eyebrow">{eyebrow}</span>
        <h1 className="sd-display mt-2 text-[var(--color-text)]">{title}</h1>
        {subtitle && (
          <p
            className={`sd-body-lg mt-3 text-[var(--color-text-secondary)] ${
              centered ? "mx-auto max-w-2xl" : "max-w-2xl"
            }`}
          >
            {subtitle}
          </p>
        )}
        {actions && (
          <div className={`mt-6 flex flex-wrap gap-3 ${centered ? "justify-center" : ""}`}>
            {actions}
          </div>
        )}
      </div>
    </header>
  );
}
