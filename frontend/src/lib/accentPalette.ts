export interface AccentPreset {
  id: string;
  name: string;
  hex: string;
}

export const DEFAULT_ACCENT = "#bd7048";

export const ACCENT_PRESETS: AccentPreset[] = [
  { id: "copper", name: "Brand Copper", hex: "#bd7048" },
  { id: "gold", name: "Saffron Gold", hex: "#b8860b" },
  { id: "emerald", name: "Herb Emerald", hex: "#15803d" },
  { id: "crimson", name: "Spiced Crimson", hex: "#b91c1c" },
  { id: "cobalt", name: "Coastal Blue", hex: "#1d4ed8" },
  { id: "plum", name: "Velvet Plum", hex: "#7e22ce" },
];
