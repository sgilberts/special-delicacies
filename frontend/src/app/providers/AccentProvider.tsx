import { useCallback, useEffect, useMemo, useState, type ReactNode } from "react";
import { useTheme } from "./useTheme";
import { AccentContext } from "./AccentContext";
import { ACCENT_PRESETS, DEFAULT_ACCENT } from "@/lib/accentPalette";
import { buildAccentTokens, normalizeHex } from "@/lib/color";

const STORAGE_KEY = "special-delicacies-accent";
const RECENT_KEY = "special-delicacies-accent-recent";
const RECENT_LIMIT = 5;

const APPLIED_PROPERTIES = [
  "--color-primary",
  "--color-primary-hover",
  "--color-accent",
  "--color-accent-hover",
  "--color-highlight",
  "--color-focus-ring",
  "--color-on-accent",
  "--brand-copper",
  "--brand-gold",
  "--accent",
  "--accent-bg",
  "--accent-border",
  "--sd-accent",
] as const;

function readStoredAccent(): string {
  try {
    return normalizeHex(localStorage.getItem(STORAGE_KEY) ?? "") ?? DEFAULT_ACCENT;
  } catch {
    return DEFAULT_ACCENT;
  }
}

function readRecent(): string[] {
  try {
    const parsed: unknown = JSON.parse(localStorage.getItem(RECENT_KEY) ?? "[]");
    if (!Array.isArray(parsed)) return [];

    return parsed
      .map((entry) => normalizeHex(String(entry)))
      .filter((entry): entry is string => Boolean(entry))
      .slice(0, RECENT_LIMIT);
  } catch {
    return [];
  }
}

/**
 * Applies the accent colour to the document root, so the whole workspace —
 * admin and storefront — follows the selection.
 *
 * Two sources feed one system: the administrator's brand default (delivered by
 * the public content payload) and the visitor's personal choice. A personal
 * choice always wins; while there is none, the brand default applies, so an
 * administrator's saved colour reaches every surface without a reload and
 * without a second theme configuration.
 */
export function AccentProvider({ children }: { children: ReactNode }) {
  const { resolvedTheme } = useTheme();
  const [accent, setAccentState] = useState<string>(readStoredAccent);
  const [brandAccent, setBrandAccentState] = useState<string>(DEFAULT_ACCENT);
  const [brandAccentConfigured, setBrandAccentConfigured] = useState(false);
  const [recent, setRecent] = useState<string[]>(readRecent);

  const setAccent = useCallback((next: string) => {
    const normalized = normalizeHex(next);
    if (!normalized) return;

    setAccentState(normalized);

    try {
      localStorage.setItem(STORAGE_KEY, normalized);
    } catch {
      // The selection still applies for this session.
    }
  }, []);

  const setBrandAccent = useCallback((next: string | null | undefined) => {
    const normalized = normalizeHex(next ?? "");
    setBrandAccentState(normalized ?? DEFAULT_ACCENT);
    setBrandAccentConfigured(Boolean(normalized));
  }, []);

  const rememberColor = useCallback((next: string) => {
    const normalized = normalizeHex(next);
    if (!normalized) return;
    if (ACCENT_PRESETS.some((preset) => preset.hex === normalized)) return;

    setRecent((previous) => {
      const nextRecent = [normalized, ...previous.filter((entry) => entry !== normalized)].slice(
        0,
        RECENT_LIMIT,
      );

      try {
        localStorage.setItem(RECENT_KEY, JSON.stringify(nextRecent));
      } catch {
        // Ignore unavailable storage.
      }

      return nextRecent;
    });
  }, []);

  const reset = useCallback(() => setAccent(DEFAULT_ACCENT), [setAccent]);

  const hasPersonalAccent = accent !== DEFAULT_ACCENT;
  // The restaurant's saved brand default is shared by the storefront and all
  // staff portals, so it takes priority over a previously cached local accent.
  const effectiveAccent = brandAccentConfigured ? brandAccent : accent;

  // Recompute whenever the effective accent or the resolved light/dark mode changes.
  useEffect(() => {
    const root = document.documentElement;

    if (effectiveAccent === DEFAULT_ACCENT) {
      APPLIED_PROPERTIES.forEach((property) => root.style.removeProperty(property));
      return;
    }

    const tokens = buildAccentTokens(effectiveAccent, resolvedTheme);

    root.style.setProperty("--color-primary", tokens.primary);
    root.style.setProperty("--color-primary-hover", tokens.primaryHover);
    root.style.setProperty("--color-accent", tokens.accent);
    root.style.setProperty("--color-accent-hover", tokens.accentHover);
    root.style.setProperty("--color-highlight", tokens.highlight);
    root.style.setProperty("--color-focus-ring", tokens.focusRing);
    root.style.setProperty("--color-on-accent", tokens.onAccent);
    root.style.setProperty("--brand-copper", tokens.accent);
    root.style.setProperty("--brand-gold", tokens.highlight);
    root.style.setProperty("--accent", tokens.accent);
    root.style.setProperty("--accent-bg", tokens.accentBg);
    root.style.setProperty("--accent-border", tokens.accentBorder);
    root.style.setProperty("--sd-accent", tokens.accent);
  }, [effectiveAccent, resolvedTheme]);

  // Keep tabs open side by side in agreement.
  useEffect(() => {
    const onStorage = (event: StorageEvent) => {
      if (event.key === STORAGE_KEY) setAccentState(readStoredAccent());
      if (event.key === RECENT_KEY) setRecent(readRecent());
    };

    window.addEventListener("storage", onStorage);
    return () => window.removeEventListener("storage", onStorage);
  }, []);

  const value = useMemo(
    () => ({
      accent: effectiveAccent,
      isDefault: !hasPersonalAccent,
      brandAccent,
      presets: ACCENT_PRESETS,
      recent,
      setAccent,
      setBrandAccent,
      rememberColor,
      reset,
    }),
    [effectiveAccent, hasPersonalAccent, brandAccent, recent, setAccent, setBrandAccent, rememberColor, reset],
  );

  return <AccentContext.Provider value={value}>{children}</AccentContext.Provider>;
}
