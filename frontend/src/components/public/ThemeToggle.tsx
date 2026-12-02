import { Sun, Moon, Monitor } from "lucide-react";
import { useTheme } from "@/app/providers/useTheme";
import type { ThemeMode } from "@/app/providers/ThemeContext";

const modes: ThemeMode[] = ["light", "dark", "system"];
const labels: Record<ThemeMode, string> = { light: "Light", dark: "Dark", system: "System" };
const icons: Record<ThemeMode, React.ReactNode> = {
  light: <Sun size={18} />, dark: <Moon size={18} />, system: <Monitor size={18} />,
};

export default function ThemeToggle() {
  const { theme, setTheme } = useTheme();
  const next = () => {
    const idx = modes.indexOf(theme);
    setTheme(modes[(idx + 1) % modes.length]);
  };
  return (
    <button
      onClick={next}
      title={`Theme: ${labels[theme]}`}
      aria-label={`Theme: ${labels[theme]}. Click to switch.`}
      className="grid h-10 w-10 shrink-0 place-items-center rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] shadow-[var(--shadow-sm)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-text)] active:scale-95"
    >
      {icons[theme]}
    </button>
  );
}
