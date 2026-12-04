import { useEffect, useState } from "react";
import { Eye, Palette, Sparkles, X } from "lucide-react";
import BrandedPageLoader from "@/components/ui/BrandedPageLoader";
import { assetUrl } from "@/lib/assetUrl";
import { ACCENT_PRESETS } from "@/lib/accentPalette";
import { normalizeHex } from "@/lib/color";

export interface BrandAppearanceValues {
  brand_primary_color: string;
  brand_accent_color: string;
  page_loader_enabled: boolean;
}

interface BrandAppearanceSettingsProps {
  values: BrandAppearanceValues;
  logoUrl: string | null;
  restaurantName: string;
  onChange: (patch: Partial<BrandAppearanceValues>) => void;
}

/**
 * Administrator controls for the global brand colours and the branded loader.
 *
 * These are the same settings every surface reads: saving them updates the
 * public website, the customer portal and the staff console through the shared
 * theme tokens, with no page reload and no second theme system.
 */
export default function BrandAppearanceSettings({
  values,
  logoUrl,
  restaurantName,
  onChange,
}: BrandAppearanceSettingsProps) {
  const [previewing, setPreviewing] = useState(false);
  const primary = normalizeHex(values.brand_primary_color);
  const accent = normalizeHex(values.brand_accent_color);

  // A preview must never trap the administrator on a fake loading screen.
  useEffect(() => {
    if (!previewing) return;
    const timer = window.setTimeout(() => setPreviewing(false), 6000);
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setPreviewing(false);
    };
    document.addEventListener("keydown", onKey);
    return () => {
      window.clearTimeout(timer);
      document.removeEventListener("keydown", onKey);
    };
  }, [previewing]);

  return (
    <div className="p-5 rounded-2xl bg-[var(--color-surface)] border border-[var(--color-border)] shadow-xs space-y-4">
      <div>
        <h2 className="text-base font-bold text-[var(--color-text)] flex items-center gap-2">
          <Palette size={18} className="text-[var(--brand-copper)]" />
          Global Brand Colours
        </h2>
        <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
          These colours set the default tokens for the public website, customer portal and staff console. Individual users can still
          choose their own accent, and Light, Dark and System modes keep their own contrast.
        </p>
      </div>

      <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
        <div>
          <label className="block text-xs font-semibold text-[var(--color-text)] mb-1" htmlFor="brand-primary">
            Primary colour (headers, ink surfaces)
          </label>
          <div className="flex items-center gap-2">
            <input
              id="brand-primary"
              type="color"
              value={primary ?? "#2a1e17"}
              onChange={(event) => onChange({ brand_primary_color: event.target.value })}
              className="h-10 w-12 shrink-0 cursor-pointer rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] p-1"
              aria-label="Primary brand colour"
            />
            <input
              type="text"
              value={values.brand_primary_color}
              onChange={(event) => onChange({ brand_primary_color: event.target.value })}
              placeholder="Shipped palette"
              className="w-full px-3.5 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--color-focus-ring)]"
            />
          </div>
          <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">
            {primary ? `Applied as ${primary}.` : "Empty uses the shipped brand palette."}
          </p>
        </div>

        <div>
          <label className="block text-xs font-semibold text-[var(--color-text)] mb-1" htmlFor="brand-accent">
            Accent colour (buttons, links, active states)
          </label>
          <div className="flex items-center gap-2">
            <input
              id="brand-accent"
              type="color"
              value={accent ?? "#bd7048"}
              onChange={(event) => onChange({ brand_accent_color: event.target.value })}
              className="h-10 w-12 shrink-0 cursor-pointer rounded-lg border border-[var(--color-border)] bg-[var(--color-background)] p-1"
              aria-label="Accent brand colour"
            />
            <input
              type="text"
              value={values.brand_accent_color}
              onChange={(event) => onChange({ brand_accent_color: event.target.value })}
              placeholder="Shipped palette"
              className="w-full px-3.5 py-2 rounded-xl bg-[var(--color-background)] border border-[var(--color-border)] text-sm text-[var(--color-text)] focus:outline-none focus:ring-2 focus:ring-[var(--color-focus-ring)]"
            />
          </div>
          <p className="mt-1 text-[11px] text-[var(--color-text-secondary)]">
            {accent ? `Applied as ${accent}.` : "Empty uses the shipped brand palette."}
          </p>
        </div>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <span className="text-[11px] font-semibold text-[var(--color-text-secondary)]">Suggested accents:</span>
        {ACCENT_PRESETS.slice(0, 5).map((preset) => (
          <button
            key={preset.id}
            type="button"
            onClick={() => onChange({ brand_accent_color: preset.hex })}
            className="inline-flex items-center gap-1.5 rounded-full border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-semibold text-[var(--color-text)] hover:border-[var(--color-accent)]"
          >
            <span className="h-3 w-3 rounded-full" style={{ background: preset.hex }} aria-hidden="true" />
            {preset.name}
          </button>
        ))}
        <button
          type="button"
          onClick={() => onChange({ brand_primary_color: "", brand_accent_color: "" })}
          className="inline-flex items-center gap-1.5 rounded-full border border-[var(--color-border)] px-2.5 py-1 text-[11px] font-semibold text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
        >
          Reset to shipped palette
        </button>
      </div>

      <div className="pt-3 border-t border-[var(--color-border)]">
        <h3 className="text-sm font-bold text-[var(--color-text)] flex items-center gap-2">
          <Sparkles size={16} className="text-[var(--brand-gold)]" />
          Branded page loader
        </h3>
        <div className="mt-2 flex flex-col sm:flex-row sm:items-center justify-between gap-3 rounded-xl border border-[var(--color-border)] bg-[var(--color-background)] p-3">
          <div className="flex items-center gap-3">
            {logoUrl ? (
              <img
                src={assetUrl(logoUrl) ?? undefined}
                alt=""
                className="h-11 w-11 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] object-contain p-1"
              />
            ) : (
              <div className="h-11 w-11 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)]" aria-hidden="true" />
            )}
            <div>
              <p className="text-xs font-bold text-[var(--color-text)]">Show the branded loader while the app starts</p>
              <p className="text-[11px] text-[var(--color-text-secondary)]">
                Uses the restaurant logo and brand colours. It is never shown during ordinary page navigation.
              </p>
            </div>
          </div>
          <div className="flex items-center gap-3 self-start sm:self-auto">
            <label className="inline-flex items-center gap-2 text-xs font-semibold text-[var(--color-text)]">
              <input
                type="checkbox"
                checked={values.page_loader_enabled}
                onChange={(event) => onChange({ page_loader_enabled: event.target.checked })}
                className="h-5 w-5 rounded border-[var(--color-border)]"
              />
              Enabled
            </label>
            <button
              type="button"
              onClick={() => setPreviewing(true)}
              className="inline-flex items-center gap-1.5 rounded-xl border border-[var(--color-border)] px-3 py-2 text-xs font-semibold text-[var(--color-text)] hover:bg-[var(--color-surface-secondary)]"
            >
              <Eye size={14} /> Preview
            </button>
          </div>
        </div>
      </div>

      {previewing ? (
        <div className="fixed inset-0 z-[120]" role="dialog" aria-modal="true" aria-label="Branded loader preview">
          <BrandedPageLoader logoUrl={logoUrl} restaurantName={restaurantName} message="Loader preview" />
          <button
            type="button"
            onClick={() => setPreviewing(false)}
            className="absolute right-4 top-4 z-[121] grid h-10 w-10 place-items-center rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text)] shadow-sm"
            aria-label="Close loader preview"
          >
            <X className="h-4 w-4" />
          </button>
        </div>
      ) : null}
    </div>
  );
}
