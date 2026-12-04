/**
 * Colour helpers behind the admin appearance customiser.
 *
 * A single accent colour is turned into the full set of theme tokens the app
 * already consumes (`--color-primary`, `--color-accent`, …). Every derived
 * value is clamped so text keeps its contrast in both light and dark mode.
 */

export interface Hsl {
  h: number;
  s: number;
  l: number;
}

const clamp = (value: number, min: number, max: number) =>
  Math.min(max, Math.max(min, value));

/** Accepts `#abc`, `abc`, `#aabbcc` and returns a lower-case `#aabbcc`, or null. */
export function normalizeHex(input: string): string | null {
  const raw = input.trim().replace(/^#/, "");

  if (/^[0-9a-f]{3}$/i.test(raw)) {
    return `#${raw
      .split("")
      .map((char) => char + char)
      .join("")}`.toLowerCase();
  }

  if (/^[0-9a-f]{6}$/i.test(raw)) {
    return `#${raw.toLowerCase()}`;
  }

  return null;
}

export function hexToHsl(hex: string): Hsl {
  const value = normalizeHex(hex) ?? "#000000";
  const r = parseInt(value.slice(1, 3), 16) / 255;
  const g = parseInt(value.slice(3, 5), 16) / 255;
  const b = parseInt(value.slice(5, 7), 16) / 255;

  const max = Math.max(r, g, b);
  const min = Math.min(r, g, b);
  const delta = max - min;
  const l = (max + min) / 2;

  let h = 0;
  let s = 0;

  if (delta !== 0) {
    s = delta / (1 - Math.abs(2 * l - 1));

    if (max === r) h = ((g - b) / delta) % 6;
    else if (max === g) h = (b - r) / delta + 2;
    else h = (r - g) / delta + 4;

    h *= 60;
    if (h < 0) h += 360;
  }

  return { h: Math.round(h), s: Math.round(s * 100), l: Math.round(l * 100) };
}

export function hslToHex({ h, s, l }: Hsl): string {
  const hue = ((h % 360) + 360) % 360;
  const saturation = clamp(s, 0, 100) / 100;
  const lightness = clamp(l, 0, 100) / 100;

  const chroma = (1 - Math.abs(2 * lightness - 1)) * saturation;
  const secondary = chroma * (1 - Math.abs(((hue / 60) % 2) - 1));
  const offset = lightness - chroma / 2;

  let rgb: [number, number, number];

  if (hue < 60) rgb = [chroma, secondary, 0];
  else if (hue < 120) rgb = [secondary, chroma, 0];
  else if (hue < 180) rgb = [0, chroma, secondary];
  else if (hue < 240) rgb = [0, secondary, chroma];
  else if (hue < 300) rgb = [secondary, 0, chroma];
  else rgb = [chroma, 0, secondary];

  const toHex = (channel: number) =>
    Math.round((channel + offset) * 255)
      .toString(16)
      .padStart(2, "0");

  return `#${toHex(rgb[0])}${toHex(rgb[1])}${toHex(rgb[2])}`;
}

/** WCAG relative luminance, used to pick readable text on a coloured surface. */
export function relativeLuminance(hex: string): number {
  const value = normalizeHex(hex) ?? "#000000";

  const channel = (start: number) => {
    const srgb = parseInt(value.slice(start, start + 2), 16) / 255;
    return srgb <= 0.03928 ? srgb / 12.92 : ((srgb + 0.055) / 1.055) ** 2.4;
  };

  return 0.2126 * channel(1) + 0.7152 * channel(3) + 0.0722 * channel(5);
}

/** Black or white — whichever reads better on top of `hex`. */
export function readableInk(hex: string): string {
  const inkDark = "#191512";
  const inkLight = "#ffffff";

  return contrastRatio(inkLight, hex) >= contrastRatio(inkDark, hex) ? inkLight : inkDark;
}

/** WCAG contrast ratio between two colours (1–21). */
export function contrastRatio(a: string, b: string): number {
  const first = relativeLuminance(a);
  const second = relativeLuminance(b);
  const lighter = Math.max(first, second);
  const darker = Math.min(first, second);

  return (lighter + 0.05) / (darker + 0.05);
}

/** The page backgrounds the accent is drawn against in each mode. */
const LIGHT_BACKGROUND = "#faf7f2";
const DARK_BACKGROUND = "#14110f";

/**
 * Nudge a brand accent until it stands out from the page background and its
 * ink stays readable. An administrator may pick any colour, so this is what
 * keeps an extreme choice (pure yellow, black, white) usable in both modes.
 */
function accessibleAccent(hex: string, mode: "light" | "dark"): string {
  const background = mode === "light" ? LIGHT_BACKGROUND : DARK_BACKGROUND;
  const direction = mode === "light" ? -2 : 2;
  const base = hexToHsl(hex);
  let lightness = base.l;
  let candidate = hex;

  for (let step = 0; step < 45; step += 1) {
    const ink = readableInk(candidate);

    if (contrastRatio(candidate, background) >= 3 && contrastRatio(ink, candidate) >= 4.5) {
      return candidate;
    }

    lightness = clamp(lightness + direction, 6, 94);
    candidate = hslToHex({ h: base.h, s: base.s, l: lightness });
  }

  return candidate;
}

function toRgba(hex: string, alpha: number): string {
  const value = normalizeHex(hex) ?? "#000000";
  const r = parseInt(value.slice(1, 3), 16);
  const g = parseInt(value.slice(3, 5), 16);
  const b = parseInt(value.slice(5, 7), 16);
  return `rgba(${r}, ${g}, ${b}, ${alpha})`;
}

export interface AccentTokens {
  primary: string;
  primaryHover: string;
  accent: string;
  accentHover: string;
  highlight: string;
  focusRing: string;
  onAccent: string;
}

/**
 * Derives the app's theme tokens from one accent colour.
 *
 * Light mode keeps the filled surfaces dark so light text stays readable;
 * dark mode inverts that relationship, mirroring the shipped brand palette.
 */
export function buildAccentTokens(
  hex: string,
  mode: "light" | "dark",
): AccentTokens {
  const base = hexToHsl(hex);
  const hue = base.h;

  if (mode === "light") {
    const accentLightness = clamp(base.l, 36, 54);
    const accent = accessibleAccent(
      hslToHex({ h: hue, s: clamp(base.s, 28, 88), l: accentLightness }),
      "light",
    );
    const tuned = hexToHsl(accent);

    return {
      primary: hslToHex({ h: hue, s: clamp(base.s, 26, 68), l: clamp(base.l, 16, 28) }),
      primaryHover: hslToHex({ h: hue, s: clamp(base.s, 26, 68), l: clamp(base.l, 16, 28) + 9 }),
      accent,
      accentHover: hslToHex({
        h: tuned.h,
        s: tuned.s,
        l: clamp(tuned.l - 8, 6, 94),
      }),
      highlight: hslToHex({ h: tuned.h, s: clamp(tuned.s, 30, 80), l: clamp(tuned.l + 20, 30, 74) }),
      focusRing: toRgba(accent, 0.28),
      onAccent: readableInk(accent),
    };
  }

  const accentLightness = clamp(base.l, 60, 74);
  const accent = accessibleAccent(
    hslToHex({ h: hue, s: clamp(base.s, 30, 88), l: accentLightness }),
    "dark",
  );
  const tuned = hexToHsl(accent);

  return {
    primary: hslToHex({ h: hue, s: clamp(base.s, 20, 60), l: clamp(base.l, 82, 90) }),
    primaryHover: hslToHex({ h: hue, s: clamp(base.s, 20, 60), l: clamp(base.l, 82, 90) + 5 }),
    accent,
    accentHover: hslToHex({
      h: tuned.h,
      s: tuned.s,
      l: clamp(tuned.l + 7, 6, 94),
    }),
    highlight: hslToHex({ h: tuned.h, s: clamp(tuned.s, 30, 80), l: clamp(tuned.l + 6, 30, 88) }),
    focusRing: toRgba(accent, 0.32),
    onAccent: readableInk(accent),
  };
}
