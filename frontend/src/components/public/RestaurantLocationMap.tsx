import { ExternalLink, MapPin } from "lucide-react";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { useRestaurantName } from "@/hooks/useRestaurantName";

function safeHttpUrl(value?: string | null): string | null {
  if (!value) return null;
  try {
    const parsed = new URL(value);
    return parsed.protocol === "https:" || parsed.protocol === "http:" ? parsed.toString() : null;
  } catch {
    return null;
  }
}

/**
 * CMS-controlled restaurant map. Uses the keyless Google Maps embed so the
 * public site does not need a billing-enabled JavaScript API key. Coordinates
 * and links come from Website Content Management; nothing is hardcoded here.
 */
export default function RestaurantLocationMap() {
  const { content } = useRestaurantContent();
  const restaurantName = useRestaurantName();

  const latitude = Number(content.location_latitude);
  const longitude = Number(content.location_longitude);
  const hasCoordinates =
    content.location_latitude !== null &&
    content.location_latitude !== "" &&
    content.location_longitude !== null &&
    content.location_longitude !== "" &&
    Number.isFinite(latitude) &&
    Number.isFinite(longitude);

  const mapLink = safeHttpUrl(content.location_map_url);
  const configuredDirections = safeHttpUrl(content.location_directions_url);

  const embedSrc = hasCoordinates
    ? `https://maps.google.com/maps?q=${latitude},${longitude}&z=16&output=embed`
    : mapLink
      ? mapLink.includes("output=embed")
        ? mapLink
        : `https://maps.google.com/maps?q=${encodeURIComponent(mapLink)}&z=16&output=embed`
      : null;

  const directionsHref = configuredDirections
    ?? (hasCoordinates
      ? `https://www.google.com/maps/dir/?api=1&destination=${latitude},${longitude}`
      : mapLink);

  return (
    <section className="pub-card overflow-hidden" aria-labelledby="restaurant-location-heading">
      <div className="flex flex-wrap items-start justify-between gap-3 border-b border-[var(--color-border)] p-5">
        <div className="flex items-start gap-3">
          <span className="grid h-11 w-11 shrink-0 place-items-center rounded-xl border border-[var(--color-border)] bg-[var(--accent-bg)] text-[var(--color-accent)]">
            <MapPin size={18} />
          </span>
          <div>
            <h2 id="restaurant-location-heading" className="font-display text-lg font-extrabold text-[var(--color-text)]">
              Find Us
            </h2>
            <p className="mt-0.5 text-sm text-[var(--color-text-secondary)]">
              {content.restaurant_address || "Restaurant address is being configured."}
            </p>
            {content.location_description && (
              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{content.location_description}</p>
            )}
          </div>
        </div>
        {directionsHref && (
          <a
            href={directionsHref}
            target="_blank"
            rel="noreferrer noopener"
            className="btn-ghost inline-flex items-center gap-1.5 rounded-xl border px-3.5 py-2 text-xs font-bold no-underline"
          >
            Get Directions <ExternalLink size={13} />
          </a>
        )}
      </div>

      {embedSrc ? (
        <div className="aspect-[16/9] w-full bg-[var(--color-surface-secondary)]">
          <iframe
            title={`Map showing ${restaurantName}`}
            src={embedSrc}
            loading="lazy"
            referrerPolicy="no-referrer-when-downgrade"
            className="h-full w-full border-0"
          />
        </div>
      ) : (
        <div className="flex min-h-[220px] flex-col items-center justify-center gap-2 p-8 text-center">
          <span className="grid h-12 w-12 place-items-center rounded-2xl bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]">
            <MapPin size={22} />
          </span>
          <p className="text-sm font-semibold text-[var(--color-text)]">Interactive map coming soon</p>
          <p className="max-w-sm text-xs text-[var(--color-text-secondary)]">
            {content.restaurant_address
              ? `Visit us at ${content.restaurant_address}. The pinned map will appear here once the restaurant location is configured.`
              : "The restaurant location will appear here once it is configured."}
          </p>
        </div>
      )}
    </section>
  );
}
