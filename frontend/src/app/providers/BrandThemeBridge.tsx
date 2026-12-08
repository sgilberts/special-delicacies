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
  const { setBrandAccent } = useAccent();

  useEffect(() => {
    setBrandAccent(content.theme_accent ?? null);
  }, [content.theme_accent, setBrandAccent]);

  return null;
}
