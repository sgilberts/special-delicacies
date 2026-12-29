import { assetUrl } from "@/lib/assetUrl";
import { prefetchGet } from "@/lib/api";
import { prefetchCustomerGet } from "@/lib/customerApi";
import { getCachedRestaurantContent } from "@/hooks/useRestaurantContent";
import { preloadRouteAsync } from "@/lib/routePreload";
import { DEFAULT_PAGE_SIZE } from "@/lib/tableModel";

/**
 * Route-aware preparation for the branded loader.
 *
 * It builds on the existing preload registry (lib/routePreload.ts) rather than
 * naming page modules twice: the loader waits for the destination's code
 * chunk, then for the critical GETs its page issues on mount. Those GETs are
 * handed to the page by the API client (see lib/prefetch.ts), so the page does
 * not start a second blocking load the moment the loader disappears.
 *
 * Only the first usable state is prepared — never every record or a secondary
 * table. Optional failures are swallowed: the loader must never stay up
 * because a non-critical request failed.
 */

const loadedImages = new Set<string>();

function preloadImage(url: string | null): Promise<void> {
  if (!url || loadedImages.has(url)) return Promise.resolve();
  loadedImages.add(url);

  return new Promise<void>((resolve) => {
    const image = new Image();
    image.decoding = "async";
    image.onload = () => resolve();
    image.onerror = () => resolve();
    image.src = url;
    if (image.complete) resolve();
  });
}

function firstHeroImage(): string | null {
  const content = getCachedRestaurantContent();
  const hero = content?.hero_items?.[0]?.image_url ?? content?.gallery_items?.[0]?.image_url ?? null;
  return assetUrl(hero);
}

type RequestStarter = () => Promise<unknown>;

/**
 * The exact GETs each page issues on mount, including the query it sends, so
 * the prefetched response is the one the page asks for.
 */
const ROUTE_REQUESTS: Record<string, () => RequestStarter[]> = {
  "/reservations": () => [() => prefetchGet("/reservations/config")],
  "/account": () => [
    () => prefetchCustomerGet("/customer/profile"),
    () => prefetchCustomerGet("/customer/orders"),
  ],
  "/admin": () => [() => prefetchGet("/admin/dashboard/stats")],
  "/admin/orders": () => [() => prefetchGet("/admin/orders", { params: { page: 1, per_page: DEFAULT_PAGE_SIZE } })],
  "/admin/customers": () => [() => prefetchGet("/admin/customers", { params: {} })],
};

/** The first visible image each route needs before it is usable. */
const ROUTE_IMAGES: Record<string, () => Array<string | null>> = {
  "/": () => [firstHeroImage()],
};

/** Prepare the destination route the first time this document shows it. */
export async function prepareRoute(pathname: string): Promise<void> {
  const code = preloadRouteAsync(pathname);
  const requests = (ROUTE_REQUESTS[pathname]?.() ?? []).map((run) => run().catch(() => undefined));
  const images = (ROUTE_IMAGES[pathname]?.() ?? []).map((url) => preloadImage(url));

  await Promise.all([code, ...requests, ...images]);
}
