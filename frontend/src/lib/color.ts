import type { ResolvedTheme } from "@/app/providers/ThemeContext";

export function normalizeHex(input: string): string | null {
  const raw = input.trim().replace(/^#/, "");
  if (/^[0-9a-fA-F]{3}$/.test(raw)) {
    return `#${raw
      .split("")
      .map((c) => c + c)
      .join("")
      .toLowerCase()}`;
  }
  if (/^[0-9a-fA-F]{6}$/.test(raw)) {
    return `#${raw.toLowerCase()}`;
  }
  return null;
}

function hexToRgb(hex: string): [number, number, number] {
  const clean = hex.replace("#", "");
  const n = parseInt(clean, 16);
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

function rgbToHex(r: number, g: number, b: number): string {
  const clamp = (v: number) => Math.max(0, Math.min(255, Math.round(v)));
  return `#${[clamp(r), clamp(g), clamp(b)]
    .map((v) => v.toString(16).padStart(2, "0"))
    .join("")}`;
}

function mix(hexA: string, hexB: string, weightB: number): string {
  const [r1, g1, b1] = hexToRgb(hexA);
  const [r2, g2, b2] = hexToRgb(hexB);
  const w = Math.max(0, Math.min(1, weightB));
  return rgbToHex(r1 + (r2 - r1) * w, g1 + (g2 - g1) * w, b1 + (b2 - b1) * w);
}

export function readableInk(hex: string): string {
  const normalized = normalizeHex(hex) ?? "#bd7048";
  const [r, g, b] = hexToRgb(normalized);
  const luminance = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
  return luminance > 0.62 ? "#14110f" : "#ffffff";
}

export function buildAccentTokens(hex: string, resolvedTheme: ResolvedTheme) {
  const base = normalizeHex(hex) ?? "#bd7048";
  const [r, g, b] = hexToRgb(base);
  const isDark = resolvedTheme === "dark";
  return {
    primary: isDark ? mix(base, "#ffffff", 0.72) : mix(base, "#14110f", 0.58),
    primaryHover: isDark ? mix(base, "#ffffff", 0.82) : mix(base, "#14110f", 0.45),
    accent: base,
    accentHover: isDark ? mix(base, "#ffffff", 0.14) : mix(base, "#000000", 0.14),
    highlight: mix(base, "#f5d799", 0.35),
    focusRing: `rgba(${r}, ${g}, ${b}, 0.35)`,
    onAccent: readableInk(base),
  };
}
