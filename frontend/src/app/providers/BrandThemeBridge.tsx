import { useEffect } from "react";
import { useAccent } from "@/app/providers/useAccent";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";

/**
 * Feeds the administrator's saved brand accent into the one accent system.
 *
 * It is a bridge, not a second theme configuration: the accent still lives in
 * `AccentProvider`, and a visitor's personal choice keeps priority.
 */
export default function BrandThemeBridge() {
  const { content } = useRestaurantContent();
  const { setBrandTheme } = useAccent();

  useEffect(() => {
    setBrandTheme({
      accent: content.theme_accent ?? null,
      mode: content.theme_color_mode ?? null,
      colors: content.theme_gradient ?? [],
    });
  }, [content.theme_accent, content.theme_color_mode, content.theme_gradient, setBrandTheme]);

  return null;
}
