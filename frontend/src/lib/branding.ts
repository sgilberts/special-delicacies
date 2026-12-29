import { getCachedRestaurantContent } from "@/hooks/useRestaurantContent";

/**
 * The restaurant's own name, in one place.
 *
 * The authoritative value is the `restaurant_name` row in the database, served
 * by `/content` and read through `useRestaurantContent`. Nothing in the app may
 * hard-code the name again: components read it from the hook, and code that
 * runs outside React (document titles, error strings built before render) reads
 * the cached value here.
 *
 * `DEFAULT_RESTAURANT_NAME` is the documented fallback for the two cases where
 * no database value can exist yet: the very first paint before `/content`
 * answers, and an unreachable API. It must never be used as a second source of
 * truth, and an empty database value falls back to it rather than rendering an
 * empty heading.
 */
export const DEFAULT_RESTAURANT_NAME = "Special Delicacies";

/** The name already resolved in this session, or the documented fallback. */
export function currentRestaurantName(): string {
  const name = getCachedRestaurantContent()?.restaurant_name?.trim();
  return name ? name : DEFAULT_RESTAURANT_NAME;
}

/** "Menu · <restaurant name>" for browser tab titles. */
export function restaurantPageTitle(section?: string): string {
  const name = currentRestaurantName();
  return section ? `${section} · ${name}` : name;
}

/** Text for a message that must name the restaurant outside a component. */
export function brandText(text: string): string {
  return text.replaceAll("{restaurant}", currentRestaurantName());
}
