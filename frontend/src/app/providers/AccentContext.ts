import { createContext } from "react";
import type { AccentPreset } from "@/lib/accentPalette";

export interface AccentContextValue {
  /** Active accent colour as a lower-case `#rrggbb`. */
  accent: string;
  /** True while the shipped brand accent is in use. */
  isDefault: boolean;
  presets: AccentPreset[];
  /** Most recently applied custom colours, newest first. */
  recent: string[];
  setAccent: (hex: string) => void;
  rememberColor: (hex: string) => void;
  reset: () => void;
}

export const AccentContext = createContext<AccentContextValue | undefined>(
  undefined,
);
