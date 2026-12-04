import { createContext } from "react";
import type { AccentPreset } from "@/lib/accentPalette";

export interface AccentContextValue {
  /** Active accent colour as a lower-case `#rrggbb`. */
  accent: string;
  /**
   * True when no personal accent is stored, so the workspace follows the
   * administrator-configured brand colour (or the shipped palette).
   */
  isDefault: boolean;
  /** Alias of `isDefault`, read explicitly where the brand link matters. */
  followsBrand: boolean;
  /** The administrator's configured brand accent, when one is saved. */
  brandAccent: string | null;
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
