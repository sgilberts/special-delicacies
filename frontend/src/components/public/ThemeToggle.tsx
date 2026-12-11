import { Contrast, Monitor, Moon, Sun } from "lucide-react";
import { motion, useReducedMotion } from "framer-motion";
import { useTheme } from "@/app/providers/useTheme";
import type { ThemeMode } from "@/app/providers/ThemeContext";

const modes: ThemeMode[] = ["system", "light", "dark", "high-contrast"];
const labels: Record<ThemeMode, string> = {
  system: "System",
  light: "Light",
  dark: "Dark",
  "high-contrast": "High Contrast",
};

export default function ThemeToggle() {
  const { theme, setTheme } = useTheme();
  const reduce = useReducedMotion();
  const next = () => {
    const idx = modes.indexOf(theme);
    setTheme(modes[(idx + 1) % modes.length]);
  };

  return (
    <motion.button
      type="button"
      onClick={next}
      whileHover={reduce ? undefined : { scale: 1.06 }}
      whileTap={reduce ? undefined : { scale: 0.92 }}
      transition={{ type: "spring", stiffness: 450, damping: 28 }}
      aria-label={`Theme: ${labels[theme]}. Click to switch.`}
      title={`Theme: ${labels[theme]}`}
      data-testid="theme-toggle"
      className="flex items-center justify-center w-10 h-10 rounded-full border transition-colors hover:border-[var(--color-accent)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
      style={{
        color: "var(--color-text)",
        background: "var(--color-surface-secondary)",
        borderColor: "var(--color-border)",
        outlineColor: "var(--color-accent)",
      }}
    >
      {theme === "light" ? (
        <Sun size={17} className="text-amber-500" aria-hidden="true" />
      ) : theme === "dark" ? (
        <Moon size={17} className="text-amber-300" aria-hidden="true" />
      ) : theme === "high-contrast" ? (
        <Contrast size={17} className="text-[#FFE17D]" aria-hidden="true" />
      ) : (
        <Monitor size={17} className="text-[var(--color-accent)]" aria-hidden="true" />
      )}
    </motion.button>
  );
}
