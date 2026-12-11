import { useEffect, useId, useRef, useState, type FormEvent } from "react";
import { createPortal } from "react-dom";
import { Check, Contrast, Monitor, Moon, Palette, Pipette, RotateCcw, Sun, X } from "lucide-react";
import { motion, useReducedMotion } from "framer-motion";
import { useAccent } from "@/app/providers/useAccent";
import { useTheme } from "@/app/providers/useTheme";
import type { ThemeMode } from "@/app/providers/ThemeContext";
import { normalizeHex, readableInk } from "@/lib/color";
import { SD_EASE_OUT, useSwipeDismiss } from "@/components/ui/MotionPrimitives";

const THEME_MODES: { id: ThemeMode; label: string; icon: typeof Sun }[] = [
  { id: "system", label: "System", icon: Monitor },
  { id: "light", label: "Light", icon: Sun },
  { id: "dark", label: "Dark", icon: Moon },
  { id: "high-contrast", label: "High Contrast", icon: Contrast },
];

const SECTION_LABEL = "text-[10px] font-bold uppercase tracking-widest";

interface AppearanceCustomizerProps {
  open: boolean;
  onClose: () => void;
}

/**
 * Right-hand appearance drawer opened from the admin header. It drives the
 * existing theme mode plus the accent colour used across the workspace, and
 * every choice is persisted for the next visit.
 */
export default function AppearanceCustomizer({ open, onClose }: AppearanceCustomizerProps) {
  const { theme, setTheme } = useTheme();
  const { accent, isDefault, presets, recent, setAccent, rememberColor, reset } = useAccent();
  const reduce = useReducedMotion();
  const onDragEnd = useSwipeDismiss("x", onClose);

  const [draft, setDraft] = useState(accent);
  const [syncedAccent, setSyncedAccent] = useState(accent);
  const titleId = useId();
  const panelRef = useRef<HTMLElement | null>(null);
  const closeRef = useRef<HTMLButtonElement | null>(null);

  const draftHex = normalizeHex(draft);

  // Follow the accent when it changes elsewhere (a preset, another tab).
  if (accent !== syncedAccent) {
    setSyncedAccent(accent);
    setDraft(accent);
  }

  // Modal behaviour: lock the page, move focus in, trap Tab, restore on close.
  useEffect(() => {
    if (!open) return;

    const previousFocus = document.activeElement as HTMLElement | null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    closeRef.current?.focus();

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        onClose();
        return;
      }

      if (event.key !== "Tab") return;

      const focusable = panelRef.current?.querySelectorAll<HTMLElement>(
        'button:not([disabled]), [href], input, select, textarea, [tabindex]:not([tabindex="-1"])',
      );
      if (!focusable || focusable.length === 0) return;

      const first = focusable[0];
      const last = focusable[focusable.length - 1];

      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      } else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    };

    document.addEventListener("keydown", onKeyDown);

    return () => {
      document.removeEventListener("keydown", onKeyDown);
      document.body.style.overflow = previousOverflow;
      previousFocus?.focus();
    };
  }, [open, onClose]);

  const applyDraft = (event: FormEvent) => {
    event.preventDefault();
    if (!draftHex) return;
    setAccent(draftHex);
    rememberColor(draftHex);
  };

  if (!open) return null;

  return createPortal(
    <div className="fixed inset-0 z-[70] flex justify-end">
      <div
        className="sd-fade-in absolute inset-0 bg-black/50"
        onClick={onClose}
        aria-hidden="true"
      />

      <motion.aside
        ref={panelRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        initial={reduce ? false : { x: "100%" }}
        animate={{ x: 0 }}
        transition={reduce ? { duration: 0 } : { duration: 0.24, ease: SD_EASE_OUT }}
        drag={reduce ? false : "x"}
        dragConstraints={{ left: 0, right: 0 }}
        dragElastic={{ left: 0, right: 0.25 }}
        onDragEnd={onDragEnd}
        className="relative flex h-full w-full max-w-[380px] flex-col border-l shadow-2xl"
        style={{ background: "var(--color-surface)", borderColor: "var(--color-border)" }}
      >
        {/* Header */}
        <div
          className="flex items-start justify-between gap-3 border-b px-5 py-4"
          style={{ borderColor: "var(--color-border)" }}
        >
          <div className="min-w-0">
            <h2
              id={titleId}
              className="flex items-center gap-2 text-base font-extrabold"
              style={{ color: "var(--color-text)" }}
            >
              <Palette className="h-4 w-4" style={{ color: "var(--color-accent)" }} aria-hidden="true" />
              Customize
            </h2>
            <p className="mt-0.5 text-xs" style={{ color: "var(--color-text-secondary)" }}>
              Personalize your dashboard experience
            </p>
          </div>
          <button
            ref={closeRef}
            type="button"
            onClick={onClose}
            className="flex h-9 w-9 flex-shrink-0 items-center justify-center rounded-lg transition-colors hover:bg-[var(--color-surface-secondary)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
            style={{ color: "var(--color-text-secondary)", outlineColor: "var(--color-text-secondary)" }}
            aria-label="Close customize panel"
          >
            <X className="h-4 w-4" aria-hidden="true" />
          </button>
        </div>

        <div className="flex-1 space-y-6 overflow-y-auto px-5 py-5">
          {/* Appearance */}
          <section>
            <h3 className={SECTION_LABEL} style={{ color: "var(--color-text-secondary)" }}>
              Appearance
            </h3>
            <div
              className="mt-2 grid grid-cols-2 gap-1.5 rounded-xl p-1.5"
              style={{ background: "var(--color-surface-secondary)" }}
              role="group"
              aria-label="Theme mode"
            >
              {THEME_MODES.map(({ id, label, icon: Icon }) => {
                const active = theme === id;

                return (
                  <button
                    key={id}
                    type="button"
                    onClick={() => setTheme(id)}
                    aria-pressed={active}
                    className={`flex min-h-[36px] items-center justify-center gap-1.5 rounded-lg px-2 text-xs font-bold transition-colors ${
                      active ? "text-[var(--color-accent)]" : ""
                    }`}
                    style={
                      active
                        ? { background: "var(--color-surface)", boxShadow: "var(--shadow-sm)" }
                        : { color: "var(--color-text-secondary)" }
                    }
                  >
                    <Icon className="h-3.5 w-3.5" aria-hidden="true" />
                    {label}
                  </button>
                );
              })}
            </div>
          </section>

          {/* Accent colour */}
          <section>
            <div className="flex items-baseline justify-between gap-2">
              <h3 className={SECTION_LABEL} style={{ color: "var(--color-text-secondary)" }}>
                Accent colour
              </h3>
              <span
                className="font-mono text-[10px] font-bold uppercase"
                style={{ color: "var(--color-text-secondary)" }}
              >
                {accent}
              </span>
            </div>

            <div className="mt-2 grid grid-cols-6 gap-2" role="group" aria-label="Accent colours">
              {presets.map((preset) => {
                const active = accent === preset.hex;

                return (
                  <button
                    key={preset.id}
                    type="button"
                    onClick={() => setAccent(preset.hex)}
                    title={preset.name}
                    aria-label={preset.name}
                    aria-pressed={active}
                    className="relative flex h-9 w-9 items-center justify-center rounded-full transition-transform hover:scale-105 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                    style={{
                      outlineColor: "var(--color-text-secondary)",
                      boxShadow: active
                        ? `0 0 0 2px var(--color-surface), 0 0 0 4px ${preset.hex}`
                        : "inset 0 0 0 1px rgba(0, 0, 0, 0.12)",
                    }}
                  >
                    <span
                      className="h-full w-full rounded-full"
                      style={{ background: preset.hex }}
                      aria-hidden="true"
                    />
                    {active && (
                      <Check
                        className="absolute h-4 w-4"
                        style={{ color: readableInk(preset.hex) }}
                        aria-hidden="true"
                      />
                    )}
                  </button>
                );
              })}
            </div>

            {recent.length > 0 && (
              <div className="mt-3">
                <p className="text-[10px] font-semibold" style={{ color: "var(--color-text-secondary)" }}>
                  Recently used
                </p>
                <div className="mt-1.5 flex flex-wrap items-center gap-1.5">
                  {recent.map((hex) => (
                    <button
                      key={hex}
                      type="button"
                      onClick={() => setAccent(hex)}
                      title={hex}
                      aria-label={`Use ${hex}`}
                      className="h-6 w-6 rounded-full transition-transform hover:scale-110 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
                      style={{
                        background: hex,
                        outlineColor: "var(--color-text-secondary)",
                        boxShadow: "inset 0 0 0 1px rgba(0, 0, 0, 0.12)",
                      }}
                    />
                  ))}
                </div>
              </div>
            )}
          </section>

          {/* Custom colour */}
          <section>
            <h3 className={SECTION_LABEL} style={{ color: "var(--color-text-secondary)" }}>
              Custom colour
            </h3>

            <form className="mt-2 flex items-center gap-2" onSubmit={applyDraft}>
              <label
                className="relative flex h-10 w-10 flex-shrink-0 cursor-pointer items-center justify-center overflow-hidden rounded-lg border"
                style={{ borderColor: "var(--color-border)" }}
                title="Pick a colour"
              >
                <span
                  className="absolute inset-0"
                  style={{ background: draftHex ?? accent }}
                  aria-hidden="true"
                />
                <Pipette
                  className="relative h-4 w-4"
                  style={{ color: readableInk(draftHex ?? accent) }}
                  aria-hidden="true"
                />
                <input
                  type="color"
                  value={draftHex ?? accent}
                  onChange={(event) => {
                    setDraft(event.target.value);
                    setAccent(event.target.value);
                  }}
                  onBlur={() => rememberColor(accent)}
                  className="absolute inset-0 h-full w-full cursor-pointer opacity-0"
                  aria-label="Choose a custom accent colour"
                />
              </label>

              <input
                type="text"
                value={draft}
                onChange={(event) => setDraft(event.target.value)}
                placeholder="#bd7048"
                spellCheck={false}
                autoComplete="off"
                aria-label="Custom accent hex value"
                aria-invalid={!draftHex}
                className="pub-input h-10 flex-1 font-mono text-sm uppercase"
              />

              <button
                type="submit"
                disabled={!draftHex}
                className="min-h-10 rounded-lg px-3 text-xs font-bold transition-opacity disabled:opacity-40"
                style={{ background: "var(--color-primary)", color: "var(--color-background)" }}
              >
                Apply
              </button>
            </form>

            {!draftHex && (
              <p className="mt-1 text-[11px]" style={{ color: "var(--color-danger)" }} role="alert">
                Enter a 3 or 6 digit hex value, for example #2563eb.
              </p>
            )}
          </section>

          {/* Live preview */}
          <section>
            <h3 className={SECTION_LABEL} style={{ color: "var(--color-text-secondary)" }}>
              Preview
            </h3>
            <div
              className="mt-2 rounded-xl border p-3"
              style={{ borderColor: "var(--color-border)", background: "var(--color-background)" }}
            >
              <div className="flex items-center gap-2">
                <span
                  className="flex h-8 w-8 flex-shrink-0 items-center justify-center rounded-lg text-[11px] font-extrabold"
                  style={{ background: "var(--color-primary)", color: "var(--color-background)" }}
                  aria-hidden="true"
                >
                  12
                </span>
                <div className="min-w-0 flex-1">
                  <p className="truncate text-xs font-bold" style={{ color: "var(--color-text)" }}>
                    Reservations today
                  </p>
                  <p className="truncate text-[11px]" style={{ color: "var(--color-text-secondary)" }}>
                    Table 4 · 7:30 PM
                  </p>
                </div>
                <span
                  className="rounded-full px-2 py-0.5 text-[10px] font-bold"
                  style={{ background: "var(--color-accent)", color: "var(--color-on-accent)" }}
                >
                  New
                </span>
              </div>

              <div className="mt-3 flex items-center gap-3">
                <button
                  type="button"
                  tabIndex={-1}
                  className="flex-1 rounded-lg px-3 py-2 text-xs font-bold"
                  style={{ background: "var(--color-primary)", color: "var(--color-background)" }}
                >
                  Primary action
                </button>
                <span
                  className="text-xs font-bold underline decoration-2 underline-offset-2"
                  style={{ color: "var(--color-accent)" }}
                >
                  Link
                </span>
              </div>

              <div className="mt-3 flex items-center gap-1.5" aria-hidden="true">
                {[0.35, 0.55, 0.75, 1].map((opacity, index) => (
                  <span
                    key={index}
                    className="h-1.5 flex-1 rounded-full"
                    style={{ background: "var(--color-accent)", opacity }}
                  />
                ))}
              </div>
            </div>
          </section>
        </div>

        {/* Footer */}
        <div className="border-t px-5 py-4" style={{ borderColor: "var(--color-border)" }}>
          <button
            type="button"
            onClick={reset}
            disabled={isDefault}
            className="flex w-full items-center justify-center gap-2 rounded-lg border px-3 py-2 text-xs font-bold transition-colors hover:bg-[var(--color-surface-secondary)] disabled:opacity-40"
            style={{ borderColor: "var(--color-border)", color: "var(--color-text)" }}
          >
            <RotateCcw className="h-3.5 w-3.5" aria-hidden="true" />
            Reset to brand colour
          </button>
          <p className="mt-2 text-center text-[10px]" style={{ color: "var(--color-text-secondary)" }}>
            Saved on this device and applied across the workspace.
          </p>
        </div>
      </motion.aside>
    </div>,
    document.body,
  );
}
