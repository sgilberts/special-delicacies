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
  return relativeLuminance(hex) > 0.42 ? "#191512" : "#ffffff";
}

export type BrandColorMode = "solid" | "gradient";

/**
 * Builds the CSS gradient the brand surfaces (primary buttons, chips, the
 * bottom nav and the loader) paint with. The administrator's own stops are used
 * verbatim — no extra colour is invented between them.
 *
 * Returns null when there are fewer than two usable stops, so callers can fall
 * back to the shipped default.
 */
export function buildGradientCss(colors: string[], angle = "135deg"): string | null {
  const stops = colors
    .map((color) => normalizeHex(color))
    .filter((color): color is string => Boolean(color));

  if (stops.length < 2) return null;

  const last = stops.length - 1;

  return `linear-gradient(${angle}, ${stops
    .map((color, index) => `${color} ${Math.round((index / last) * 100)}%`)
    .join(", ")})`;
}

/** Readable ink for a gradient surface, judged on its middle stop. */
export function gradientInk(colors: string[]): string {
  const stops = colors
    .map((color) => normalizeHex(color))
    .filter((color): color is string => Boolean(color));

  if (stops.length === 0) return "#ffffff";

  return readableInk(stops[Math.floor((stops.length - 1) / 2)]);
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
  accentBg: string;
  accentBorder: string;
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
  mode: "light" | "dark" | "high-contrast",
): AccentTokens {
  const base = hexToHsl(hex);
  const hue = base.h;

  if (mode === "high-contrast") {
    const accent = hslToHex({ h: hue, s: clamp(base.s, 72, 100), l: 72 });
    return {
      primary: "#FFE17D",
      primaryHover: "#FFF0B3",
      accent,
      accentHover: hslToHex({ h: hue, s: clamp(base.s, 72, 100), l: 80 }),
      accentBg: toRgba(accent, 0.22),
      accentBorder: "#FFFFFF",
      highlight: "#FFE17D",
      focusRing: "#FFE17D",
      onAccent: "#050505",
    };
  }

  if (mode === "light") {
    const accentLightness = clamp(base.l, 36, 54);
    const accent = hslToHex({ h: hue, s: clamp(base.s, 28, 88), l: accentLightness });

    return {
      primary: hslToHex({ h: hue, s: clamp(base.s, 26, 68), l: clamp(base.l, 16, 28) }),
      primaryHover: hslToHex({ h: hue, s: clamp(base.s, 26, 68), l: clamp(base.l, 16, 28) + 9 }),
      accent,
      accentHover: hslToHex({
        h: hue,
        s: clamp(base.s, 28, 88),
        l: Math.max(28, accentLightness - 8),
      }),
      accentBg: toRgba(accent, 0.12),
      accentBorder: toRgba(accent, 0.32),
      highlight: hslToHex({ h: hue, s: clamp(base.s, 30, 80), l: clamp(accentLightness + 20, 58, 74) }),
      focusRing: toRgba(accent, 0.28),
      onAccent: readableInk(accent),
    };
  }

  const accentLightness = clamp(base.l, 60, 74);
  const accent = hslToHex({ h: hue, s: clamp(base.s, 30, 88), l: accentLightness });

  return {
    primary: hslToHex({ h: hue, s: clamp(base.s, 20, 60), l: clamp(base.l, 82, 90) }),
    primaryHover: hslToHex({ h: hue, s: clamp(base.s, 20, 60), l: clamp(base.l, 82, 90) + 5 }),
    accent,
    accentHover: hslToHex({
      h: hue,
      s: clamp(base.s, 30, 88),
      l: Math.min(84, accentLightness + 7),
    }),
    accentBg: toRgba(accent, 0.16),
    accentBorder: toRgba(accent, 0.35),
    highlight: hslToHex({ h: hue, s: clamp(base.s, 30, 80), l: clamp(accentLightness + 6, 66, 82) }),
    focusRing: toRgba(accent, 0.32),
    onAccent: readableInk(accent),
  };
}
