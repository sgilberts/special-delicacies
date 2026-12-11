import { createContext } from "react";

export type ThemeMode = "system" | "light" | "dark" | "high-contrast";
export type ResolvedTheme = "light" | "dark" | "high-contrast";

export interface ThemeContextValue {
  theme: ThemeMode;
  resolvedTheme: ResolvedTheme;
  setTheme: (theme: ThemeMode) => void;
}

export const ThemeContext = createContext<ThemeContextValue | undefined>(
  undefined,
);
