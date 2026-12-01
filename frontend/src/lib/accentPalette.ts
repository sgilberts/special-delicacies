export interface AccentPreset {
  id: string;
  name: string;
  hex: string;
}

/** The shipped brand accent — selecting it restores the original stylesheet. */
export const ACCENT_PRESETS: AccentPreset[] = [
  { id: "brand", name: "Brand copper", hex: "#bd7048" },
  { id: "ocean", name: "Ocean blue", hex: "#2563eb" },
  { id: "emerald", name: "Emerald", hex: "#0f9d6b" },
  { id: "teal", name: "Teal", hex: "#0e8c8c" },
  { id: "indigo", name: "Indigo", hex: "#4f46e5" },
  { id: "purple", name: "Royal purple", hex: "#7c3aed" },
  { id: "rose", name: "Rose", hex: "#e11d62" },
  { id: "crimson", name: "Crimson", hex: "#d93a45" },
  { id: "amber", name: "Amber", hex: "#c77b12" },
  { id: "sage", name: "Sage", hex: "#78866c" },
  { id: "graphite", name: "Graphite", hex: "#475569" },
];

export const DEFAULT_ACCENT = ACCENT_PRESETS[0].hex;
