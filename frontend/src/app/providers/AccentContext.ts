import { createContext } from "react";
import type { AccentPreset } from "@/lib/accentPalette";
import type { BrandColorMode } from "@/lib/color";

/** The administrator's brand fill: one accent plus an optional colour ramp. */
export interface BrandTheme {
  accent: string | null;
  mode: BrandColorMode | null;
  colors: string[];
}

export interface AccentContextValue {
  /** Active accent colour as a lower-case `#rrggbb`. */
  accent: string;
  /** True while the visitor has not chosen a personal accent. */
  isDefault: boolean;
  /** The administrator-configured brand accent every surface falls back to. */
  brandAccent: string;
  presets: AccentPreset[];
  /** Most recently applied custom colours, newest first. */
  recent: string[];
  setAccent: (hex: string) => void;
  /** Apply the administrator's brand fill; ignored once a personal accent exists. */
  setBrandTheme: (theme: BrandTheme) => void;
  rememberColor: (hex: string) => void;
  reset: () => void;
}

export const AccentContext = createContext<AccentContextValue | undefined>(
  undefined,
);
