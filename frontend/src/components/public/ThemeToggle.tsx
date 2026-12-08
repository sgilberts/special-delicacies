import { Sun, Moon, Monitor } from "lucide-react";
import { useTheme } from "@/app/providers/useTheme";
import type { ThemeMode } from "@/app/providers/ThemeContext";

const modes: ThemeMode[] = ["light", "dark", "system"];
const labels: Record<ThemeMode, string> = { light: "Light", dark: "Dark", system: "System" };

export default function ThemeToggle() {
  const { theme, setTheme } = useTheme();
  const next = () => {
    const idx = modes.indexOf(theme);
    setTheme(modes[(idx + 1) % modes.length]);
  };

  return (
    <button
      type="button"
      onClick={next}
      aria-label={`Theme: ${labels[theme]}. Click to switch.`}
      title={`Theme: ${labels[theme]}`}
      data-testid="theme-toggle"
      className="flex items-center justify-center w-10 h-10 rounded-full border transition-all hover:scale-105 hover:border-[var(--color-accent)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
      style={{
        color: "var(--color-text)",
        background: "var(--color-surface-secondary)",
        borderColor: "var(--color-border)",
        outlineColor: "var(--color-accent)",
      }}
    >
      {theme === "light" ? (
        <Sun size={17} className="text-amber-500" />
      ) : theme === "dark" ? (
        <Moon size={17} className="text-amber-300" />
      ) : (
        <Monitor size={17} className="text-[var(--color-accent)]" />
      )}
    </button>
  );
}
