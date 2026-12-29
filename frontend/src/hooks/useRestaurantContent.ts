import { useEffect, useState } from "react";
import api from "@/lib/api";
import { applyFavicon, assetUrl, versionedAssetUrl } from "@/lib/assetUrl";
import { applyBrandedMetadata } from "@/lib/documentMetadata";
import echo from "@/lib/echo";
import {
  faviconSource,
  readCachedBranding,
  writeCachedBranding,
  type BrandingSnapshot,
} from "@/lib/brandingCache";
import type { ApiResponse, PublicContentResponse } from "@/types/api";

const DEFAULT_CONTENT: PublicContentResponse = {
  restaurant_name: "Special Delicacies",
  restaurant_phone: "+233 30 123 4567",
  restaurant_email: "contact@special-delicacies.local",
  restaurant_address: "100 Gourmet Boulevard, Culinary Quarter",
  currency: "GHS",
  currency_symbol: "GH₵",
  operating_hours: "11:00 - 22:00",
  opening_hours_days: "Monday – Sunday: 11:00 AM – 10:00 PM",
  dine_in_enabled: true,
  delivery_enabled: true,
  restaurant_logo: null,
  favicon_url: null,
  hero_title: "Special Delicacies",
  hero_subtitle: "Fine Dining & Takeaway Experience",
  hero_announcement: "Authentic culinary craftsmanship, served daily",
  about_story:
    "Special Delicacies was founded with a singular conviction: that exceptional food brings communities together. What began as a humble dream has grown into a destination where guests can delight in authentic, thoughtfully prepared meals made from the freshest ingredients.",
  about_mission: "Quality Food, Community First, Excellence Always",
  gallery_items: [],
  hero_items: [],
};

/**
 * The last branding the server confirmed. Hydrating the hook from it means the
 * configured logo and name are present on the very first render, so the app
 * never paints a default mark and then swaps it for the real one. Only the
 * branding fields are restored; page content is always fetched fresh.
 */
const cachedBranding: BrandingSnapshot | null = typeof window === "undefined" ? null : readCachedBranding();

const BOOT_CONTENT: PublicContentResponse = cachedBranding
  ? {
      ...DEFAULT_CONTENT,
      restaurant_name: cachedBranding.name,
      restaurant_logo: cachedBranding.logo,
      favicon_url: cachedBranding.favicon,
      theme_accent: cachedBranding.accent,
      page_loader_enabled: cachedBranding.loaderEnabled,
      branding_version: cachedBranding.version || null,
    }
  : DEFAULT_CONTENT;

// The inline bootstrap in index.html already applied the cached favicon before
// the bundle ran; applying it again here keeps one authoritative icon link for
// the SPA session without a second network request.
if (cachedBranding?.favicon) {
  applyFavicon(cachedBranding.favicon);
}

let cachedContent: PublicContentResponse | null = null;
let inflight: Promise<PublicContentResponse> | null = null;

export function invalidateRestaurantContent() {
  cachedContent = null;
}

/** The branding already resolved in this session, for route preparation. */
export function getCachedRestaurantContent(): PublicContentResponse | null {
  return cachedContent;
}

export function useRestaurantContent() {
  const [content, setContent] = useState<PublicContentResponse>(cachedContent ?? BOOT_CONTENT);
  const [loading, setLoading] = useState(!cachedContent);
  const [reloadKey, setReloadKey] = useState(0);

  // The CMS dispatches this event after a successful save so open public pages
  // immediately request the new content instead of keeping the in-memory copy.
  useEffect(() => {
    const handler = () => {
      cachedContent = null;
      setReloadKey((key) => key + 1);
    };
    window.addEventListener("restaurant-content-updated", handler);
    return () => window.removeEventListener("restaurant-content-updated", handler);
  }, []);

  // A rename saved in another browser session reaches this one over the public
  // `restaurant.branding` channel. Only the announcement travels; the page
  // re-reads `/content` so every consumer gets the same validated payload.
  useEffect(() => {
    // With no broadcaster configured this is the no-op client, so the polling
    // path (and the local save event) still keeps the page current.
    const channel = echo.channel("restaurant.branding");
    channel.listen(".branding.updated", () => {
      cachedContent = null;
      setReloadKey((key) => key + 1);
    });
    return () => {
      channel.stopListening(".branding.updated");
    };
  }, []);

  useEffect(() => {
    let active = true;
    if (cachedContent) {
      setContent(cachedContent);
      setLoading(false);
      return;
    }

    if (!inflight) {
      inflight = api
        .get<ApiResponse<PublicContentResponse>>("/content")
        .then((res) => {
          const data = res.data?.data ?? DEFAULT_CONTENT;
          cachedContent = data;
          const iconSource = faviconSource(data);
          applyFavicon(iconSource, data.branding_version);
          applyBrandedMetadata(data.restaurant_name);
          writeCachedBranding(data, {
            logo: assetUrl(data.restaurant_logo),
            favicon: versionedAssetUrl(iconSource, data.branding_version),
          });
          return data;
        })
        .catch(() => (cachedBranding ? BOOT_CONTENT : DEFAULT_CONTENT))
        .finally(() => {
          inflight = null;
        });
    }

    inflight.then((data) => {
      if (active) {
        setContent(data);
        setLoading(false);
      }
    });

    return () => {
      active = false;
    };
  }, [reloadKey]);

  return { content, loading, resolved: Boolean(cachedContent) || Boolean(cachedBranding) };
}
