export interface AccentPreset {
  id: string;
  name: string;
  hex: string;
}

/** The shipped brand accent — selecting it restores the original stylesheet. */
export const ACCENT_PRESETS: AccentPreset[] = [
  { id: "brand", name: "Terracotta copper", hex: "#bd7048" },
  { id: "gold", name: "Radiant gold", hex: "#c08a3e" },
  { id: "saffron", name: "Saffron", hex: "#d9942f" },
  { id: "mango", name: "Mango", hex: "#e5742b" },
  { id: "chili", name: "Chili", hex: "#d93a45" },
  { id: "basil", name: "Basil", hex: "#2f8b58" },
  { id: "ocean", name: "Ocean", hex: "#1f8a9c" },
  { id: "plum", name: "Plum", hex: "#7c4bc4" },
  { id: "sage", name: "Sage", hex: "#6b7a5e" },
  { id: "espresso", name: "Roasted espresso", hex: "#4a3226" },
];

export const DEFAULT_ACCENT = ACCENT_PRESETS[0].hex;
