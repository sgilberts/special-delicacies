import { useCallback, useEffect, useMemo, useState, type ReactNode } from "react";
import { useTheme } from "./useTheme";
import { AccentContext } from "./AccentContext";
import { ACCENT_PRESETS, DEFAULT_ACCENT } from "@/lib/accentPalette";
import { buildAccentTokens, normalizeHex } from "@/lib/color";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";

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
] as const;

/** A stored personal accent, or null when the user follows the brand default. */
function readStoredAccent(): string | null {
  try {
    return normalizeHex(localStorage.getItem(STORAGE_KEY) ?? "");
  } catch {
    return null;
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
 * Applies the workspace colour tokens.
 *
 * Precedence: a personal accent chosen in the appearance drawer wins; without
 * one, the administrator's configured brand colour applies; without either, the
 * shipped brand palette is left untouched. The brand colour comes from the
 * restaurant settings, so changing it in admin updates the public website and
 * every signed-in surface without a page reload.
 */
export function AccentProvider({ children }: { children: ReactNode }) {
  const { resolvedTheme } = useTheme();
  const { content } = useRestaurantContent();
  const [personalAccent, setPersonalAccentState] = useState<string | null>(readStoredAccent);
  const [recent, setRecent] = useState<string[]>(readRecent);

  const brandAccent = normalizeHex(content.brand_accent_color ?? "") ?? normalizeHex(content.brand_primary_color ?? "");
  const brandPrimary = normalizeHex(content.brand_primary_color ?? "");
  const accent = personalAccent ?? brandAccent ?? DEFAULT_ACCENT;

  const setAccent = useCallback((next: string) => {
    const normalized = normalizeHex(next);
    if (!normalized) return;

    setPersonalAccentState(normalized);

    try {
      localStorage.setItem(STORAGE_KEY, normalized);
    } catch {
      // The selection still applies for this session.
    }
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

  // Returning to the brand default clears the personal override entirely.
  const reset = useCallback(() => {
    setPersonalAccentState(null);

    try {
      localStorage.removeItem(STORAGE_KEY);
    } catch {
      // The session still follows the brand colour.
    }
  }, []);

  // Recompute whenever the effective accent or the resolved light/dark mode
  // changes. The brand colour is also written to the legacy --brand-* tokens
  // that older surfaces still consume.
  useEffect(() => {
    const root = document.documentElement;
    const followsBrand = personalAccent === null;
    const hasBrandColour = brandAccent !== null || brandPrimary !== null;

    if (followsBrand && !hasBrandColour) {
      APPLIED_PROPERTIES.forEach((property) => root.style.removeProperty(property));
      return;
    }

    const tokens = buildAccentTokens(accent, resolvedTheme);
    const primaryTokens = brandPrimary !== null ? buildAccentTokens(brandPrimary, resolvedTheme) : null;

    root.style.setProperty("--color-primary", primaryTokens?.primary ?? tokens.primary);
    root.style.setProperty("--color-primary-hover", primaryTokens?.primaryHover ?? tokens.primaryHover);
    root.style.setProperty("--color-accent", tokens.accent);
    root.style.setProperty("--color-accent-hover", tokens.accentHover);
    root.style.setProperty("--color-highlight", tokens.highlight);
    root.style.setProperty("--color-focus-ring", tokens.focusRing);
    root.style.setProperty("--color-on-accent", tokens.onAccent);
    root.style.setProperty("--brand-copper", tokens.accent);
    root.style.setProperty("--brand-gold", tokens.highlight);
  }, [accent, personalAccent, brandAccent, brandPrimary, resolvedTheme]);

  // Keep tabs open side by side in agreement.
  useEffect(() => {
    const onStorage = (event: StorageEvent) => {
      if (event.key === STORAGE_KEY) setPersonalAccentState(readStoredAccent());
      if (event.key === RECENT_KEY) setRecent(readRecent());
    };

    window.addEventListener("storage", onStorage);
    return () => window.removeEventListener("storage", onStorage);
  }, []);

  const value = useMemo(
    () => ({
      accent,
      isDefault: personalAccent === null,
      followsBrand: personalAccent === null,
      brandAccent,
      presets: ACCENT_PRESETS,
      recent,
      setAccent,
      rememberColor,
      reset,
    }),
    [accent, personalAccent, brandAccent, recent, setAccent, rememberColor, reset],
  );

  return <AccentContext.Provider value={value}>{children}</AccentContext.Provider>;
}
