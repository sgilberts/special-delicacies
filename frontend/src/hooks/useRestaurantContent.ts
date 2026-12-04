import { useCallback, useEffect, useState } from "react";
import api from "@/lib/api";
import { applyFavicon } from "@/lib/assetUrl";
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

let cachedContent: PublicContentResponse | null = null;
let inflight: Promise<PublicContentResponse> | null = null;

export function invalidateRestaurantContent() {
  cachedContent = null;
}

export function useRestaurantContent() {
  const [content, setContent] = useState<PublicContentResponse>(cachedContent ?? DEFAULT_CONTENT);
  const [loading, setLoading] = useState(!cachedContent);
  const [reloadKey, setReloadKey] = useState(0);

  const reload = useCallback(() => {
    cachedContent = null;
    setLoading(true);
    setReloadKey((key) => key + 1);
  }, []);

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
          applyFavicon(data.favicon_url);
          return data;
        })
        .catch(() => DEFAULT_CONTENT)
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

  return { content, loading, reload };
}
