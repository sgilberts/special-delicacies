import { useEffect } from "react";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { DEFAULT_RESTAURANT_NAME } from "@/lib/branding";

/**
 * The current restaurant name for any component, public or staff-facing.
 *
 * It reads the same cached `/content` payload the public website uses, so the
 * header, the sidebar, the printable receipt and the browser title all show the
 * one value an administrator saved — and all of them update together when the
 * `restaurant.branding` broadcast (or the local save event) invalidates it.
 */
export function useRestaurantName(): string {
  const { content } = useRestaurantContent();
  const name = content.restaurant_name?.trim();
  return name ? name : DEFAULT_RESTAURANT_NAME;
}

/** Keeps `document.title` on the live brand, e.g. "Menu · Bella's Kitchen". */
export function useDocumentTitle(section?: string): void {
  const name = useRestaurantName();
  useEffect(() => {
    document.title = section ? `${section} · ${name}` : name;
  }, [section, name]);
}
