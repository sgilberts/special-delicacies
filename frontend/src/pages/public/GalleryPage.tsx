import { useState } from "react";
import { X } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";
import type { WebsiteGalleryItem } from "@/types/api";

export default function GalleryPage() {
  const { content } = useRestaurantContent();
  const items = content.gallery_items ?? [];
  const [selected, setSelected] = useState<WebsiteGalleryItem | null>(null);

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12">
      <SectionHeading
        eyebrow="Visual Showcase"
        title="Our Gallery"
        subtitle="Dishes from our charcoal pass, intimate dining room moments, and curated event spreads."
      />

      {items.length === 0 ? (
        <div className="mt-10 pub-card p-12 text-center text-sm text-[var(--color-text-secondary)]">
          No gallery items published yet.
        </div>
      ) : (
        <div className="mt-9 grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
          {items.map((item) => (
            <figure
              key={item.id}
              onClick={() => setSelected(item)}
              className="pub-card pub-card-hover overflow-hidden cursor-pointer group"
            >
              <div className="relative aspect-[16/10] w-full overflow-hidden bg-[var(--color-surface-secondary)]">
                <img
                  src={assetUrl(item.image_url) ?? "/images/hero-jollof.jpg"}
                  alt={item.title}
                  loading="lazy"
                  className="h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
                />
                {item.category && (
                  <span className="absolute top-3 left-3 rounded-full bg-black/65 px-3 py-1 text-[10px] font-bold uppercase tracking-widest text-white backdrop-blur-xs">
                    {item.category}
                  </span>
                )}
              </div>
              <figcaption className="p-5">
                <h2 className="font-display text-lg font-extrabold text-[var(--color-text)] group-hover:text-[var(--color-accent)] transition-colors">
                  {item.title}
                </h2>
                {item.description && (
                  <p className="mt-2 text-sm leading-relaxed text-[var(--color-text-secondary)] line-clamp-2">
                    {item.description}
                  </p>
                )}
              </figcaption>
            </figure>
          ))}
        </div>
      )}

      {selected && (
        <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true">
          <div className="sd-fade-in fixed inset-0 bg-black/75 backdrop-blur-sm" onClick={() => setSelected(null)} />
          <div className="sd-sheet-up relative z-10 w-full max-w-3xl overflow-hidden rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl">
            <button
              type="button"
              onClick={() => setSelected(null)}
              aria-label="Close gallery preview"
              className="absolute right-4 top-4 z-10 grid h-10 w-10 place-items-center rounded-full bg-black/60 text-white hover:bg-black/80"
            >
              <X size={18} />
            </button>
            <img
              src={assetUrl(selected.image_url) ?? "/images/hero-jollof.jpg"}
              alt={selected.title}
              className="max-h-[60vh] w-full object-cover"
            />
            <div className="p-6">
              {selected.category && (
                <p className="text-xs font-bold uppercase tracking-widest text-[var(--color-accent)]">{selected.category}</p>
              )}
              <h3 className="font-display mt-1 text-xl font-extrabold">{selected.title}</h3>
              {selected.description && (
                <p className="mt-2 text-sm text-[var(--color-text-secondary)]">{selected.description}</p>
              )}
            </div>
          </div>
        </div>
      )}
    </div>
  );
}
