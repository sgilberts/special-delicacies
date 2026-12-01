import type { ReactNode } from "react";
import { Download, Search } from "lucide-react";
import { REPORT_PRESETS, type ReportPreset } from "@/lib/reports";

type Props = {
  preset: ReportPreset;
  from: string;
  to: string;
  onPreset: (value: ReportPreset) => void;
  onFrom: (value: string) => void;
  onTo: (value: string) => void;
  search?: string;
  onSearch?: (value: string) => void;
  searchPlaceholder?: string;
  onExport?: () => void;
  exporting?: boolean;
  canExport?: boolean;
  periodLabel?: string;
  children?: ReactNode;
};

const inputClass =
  "min-h-10 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] px-3 text-sm text-[var(--color-text)]";

/** Date preset, search and export controls shared by every report panel. */
export default function ReportControls({
  preset,
  from,
  to,
  onPreset,
  onFrom,
  onTo,
  search,
  onSearch,
  searchPlaceholder = "Search",
  onExport,
  exporting = false,
  canExport = false,
  periodLabel,
  children,
}: Props) {
  return (
    <section className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-4 shadow-sm sm:p-5">
      <div className="flex flex-col gap-4 xl:flex-row xl:items-center xl:justify-between">
        <div className="flex flex-wrap gap-2">
          {REPORT_PRESETS.map((option) => (
            <button
              key={option.value}
              type="button"
              onClick={() => onPreset(option.value)}
              aria-pressed={preset === option.value}
              className={`min-h-10 rounded-xl px-3 text-sm font-semibold transition-colors ${
                preset === option.value
                  ? "bg-[var(--color-accent)] text-white"
                  : "bg-[var(--color-background)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
              }`}
            >
              {option.label}
            </button>
          ))}
        </div>

        <div className="flex flex-wrap items-center gap-2">
          {preset === "custom" && (
            <>
              <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
                From
                <input type="date" value={from} onChange={(event) => onFrom(event.target.value)} className={`${inputClass} ml-2`} />
              </label>
              <label className="text-xs font-semibold text-[var(--color-text-secondary)]">
                To
                <input type="date" value={to} onChange={(event) => onTo(event.target.value)} className={`${inputClass} ml-2`} />
              </label>
            </>
          )}

          {onSearch && (
            <label className="relative">
              <Search size={15} className="absolute left-3 top-3 text-[var(--color-text-secondary)]" />
              <input
                value={search ?? ""}
                onChange={(event) => onSearch(event.target.value)}
                placeholder={searchPlaceholder}
                aria-label={searchPlaceholder}
                className="min-h-10 w-full rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] pl-9 pr-3 text-sm text-[var(--color-text)] sm:w-56"
              />
            </label>
          )}

          {onExport && canExport && (
            <button
              type="button"
              onClick={onExport}
              disabled={exporting}
              className="inline-flex min-h-10 items-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-bold text-white disabled:opacity-60"
            >
              <Download size={15} />
              {exporting ? "Preparing…" : "Export CSV"}
            </button>
          )}
        </div>
      </div>

      {(periodLabel || children) && (
        <div className="mt-3 flex flex-col gap-2 border-t border-[var(--color-border)] pt-3 text-xs text-[var(--color-text-secondary)] sm:flex-row sm:items-center sm:justify-between">
          {periodLabel && <p>{periodLabel}</p>}
          {children}
        </div>
      )}
    </section>
  );
}
