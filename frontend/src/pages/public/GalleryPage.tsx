import { useEffect, useMemo, useState } from "react";
import { Images, X, ZoomIn } from "lucide-react";
import PageHeader from "@/components/public/PageHeader";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";
import type { WebsiteGalleryItem } from "@/types/api";

type CategoryFilter = "All" | "Food" | "Restaurant" | "Events";

export default function GalleryPage() {
  const { content } = useRestaurantContent();
  const [filter, setFilter] = useState<CategoryFilter>("All");
  const [selectedItem, setSelectedItem] = useState<WebsiteGalleryItem | null>(null);
  const galleryItems = content.gallery_items ?? [];
  const filteredItems = useMemo(
    () => (filter === "All" ? galleryItems : galleryItems.filter((item) => item.category === filter)),
    [filter, galleryItems],
  );

  useEffect(() => {
    document.title = "Gallery | Special Delicacies";
  }, []);

  useEffect(() => {
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key === "Escape") setSelectedItem(null);
    };
    window.addEventListener("keydown", closeOnEscape);
    return () => window.removeEventListener("keydown", closeOnEscape);
  }, []);

  return (
    <div className="flex min-h-screen w-full flex-col bg-[var(--color-background)]">
      <PageHeader
        eyebrow="Moments in focus"
        title="Gallery"
        subtitle="A visual taste of Special Delicacies."
      />

      <section className="border-b border-[var(--color-border)] bg-[var(--color-background)] py-4">
        <div className="sd-container">
          <div className="sd-tabs" role="tablist" aria-label="Gallery categories">
            {(["All", "Food", "Restaurant", "Events"] as CategoryFilter[]).map((category) => (
              <button
                key={category}
                type="button"
                role="tab"
                aria-selected={filter === category}
                onClick={() => setFilter(category)}
                className="sd-tab"
              >
                {category}
              </button>
            ))}
          </div>
        </div>
      </section>

      <section className="sd-section flex-1">
        <div className="sd-container">
          {filteredItems.length ? (
            <div className="grid grid-cols-2 gap-3 sm:gap-4 md:grid-cols-3 md:gap-6 lg:grid-cols-4">
              {filteredItems.map((item) => (
                <button
                  key={item.id}
                  type="button"
                  onClick={() => setSelectedItem(item)}
                  aria-label={`View ${item.title}`}
                  className="sd-card group relative aspect-square text-left transition duration-300 hover:scale-[1.02] hover:shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--color-accent)] motion-reduce:transition-none"
                >
                  <img
                    src={assetUrl(item.image_url ?? null) ?? undefined}
                    alt={item.title}
                    loading="lazy"
                    decoding="async"
                    className="h-full w-full object-cover"
                  />
                  <div className="absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/85 via-black/40 to-transparent p-3 pt-14 text-white sm:p-4 sm:pt-20">
                    <span className="block text-xs font-bold sm:text-sm">{item.title}</span>
                    <span className="mt-1 line-clamp-2 block text-[10px] text-white/80 sm:text-xs">
                      {item.description}
                    </span>
                  </div>
                  <div className="absolute inset-0 flex items-center justify-center bg-black/30 opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100 motion-reduce:transition-none">
                    <span className="rounded-full bg-white/90 p-3 text-[var(--brand-espresso)]">
                      <ZoomIn size={20} />
                    </span>
                  </div>
                </button>
              ))}
            </div>
          ) : (
            <div className="sd-card mx-auto flex max-w-lg flex-col items-center px-6 py-16 text-center">
              <Images size={40} className="mb-3 text-[var(--color-accent)]" />
              <p className="sd-label text-[var(--color-text)]">No published gallery photos yet.</p>
              <p className="sd-body mt-1 text-[var(--color-text-secondary)]">
                Please visit again to see moments from our restaurant.
              </p>
            </div>
          )}
        </div>
      </section>

      {selectedItem && (
        <div
          className="sd-overlay"
          onClick={() => setSelectedItem(null)}
          role="dialog"
          aria-modal="true"
          aria-label={selectedItem.title}
        >
          <div
            className="sd-sheet sd-sheet--wide"
            onClick={(event) => event.stopPropagation()}
          >
            <div className="sd-sheet__header">
              <div className="min-w-0 flex-1">
                <h2 className="sd-headline-sm truncate text-[var(--color-text)]">
                  {selectedItem.title}
                </h2>
                <span className="sd-eyebrow mt-1">{selectedItem.category}</span>
              </div>
              <button
                type="button"
                onClick={() => setSelectedItem(null)}
                className="sd-btn sd-btn--ghost sd-btn--icon shrink-0"
                aria-label="Close gallery image"
              >
                <X size={22} />
              </button>
            </div>
            <div className="sd-sheet__body">
              <img
                src={assetUrl(selectedItem.image_url ?? null) ?? undefined}
                alt={selectedItem.title}
                className="max-h-[60vh] w-full rounded-[var(--radius-md)] border border-[var(--color-border)] object-contain"
              />
              {selectedItem.description && (
                <p className="sd-body mt-4 text-[var(--color-text-secondary)]">
                  {selectedItem.description}
                </p>
              )}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
