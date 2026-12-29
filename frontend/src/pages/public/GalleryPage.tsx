import { useEffect, useMemo, useState } from "react";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import { X } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import { MotionCard, SD_EASE_OUT } from "@/components/ui/MotionPrimitives";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";
import type { WebsiteGalleryItem } from "@/types/api";

export default function GalleryPage() {
  const { content } = useRestaurantContent();
  const items = useMemo(() => content.gallery_items ?? [], [content.gallery_items]);
  const [selected, setSelected] = useState<WebsiteGalleryItem | null>(null);
  const [activeCategory, setActiveCategory] = useState<string>("All");
  const reduce = useReducedMotion();

  const categories = useMemo(() => {
    const unique = Array.from(new Set(items.map((item) => item.category?.trim()).filter(Boolean))) as string[];
    return ["All", ...unique];
  }, [items]);

  const filteredItems = useMemo(
    () => (activeCategory === "All" ? items : items.filter((item) => item.category?.trim() === activeCategory)),
    [activeCategory, items],
  );

  useEffect(() => {
    if (!selected) return;
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        setSelected(null);
      }
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [selected]);

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-10 md:py-12">
      <div className="flex flex-col md:flex-row md:items-end justify-between gap-6">
        <SectionHeading
          eyebrow="Visual Showcase"
          title="Our Gallery"
          subtitle="Dishes from our charcoal pass, intimate dining room moments, and curated event spreads."
        />

        {categories.length > 1 && (
          <div className="flex flex-wrap gap-2" role="tablist" aria-label="Filter gallery by category">
            {categories.map((cat) => {
              const active = activeCategory === cat;
              return (
                <button
                  key={cat}
                  type="button"
                  role="tab"
                  aria-selected={active}
                  onClick={() => setActiveCategory(cat)}
                  className={`rounded-full px-4 py-1.5 text-xs font-bold border transition-all ${
                    active
                      ? "border-transparent text-white shadow-sm"
                      : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                  }`}
                  style={active ? { background: "var(--gradient-sunset-spice)" } : undefined}
                >
                  {cat}
                </button>
              );
            })}
          </div>
        )}
      </div>

      {filteredItems.length === 0 ? (
        <div className="mt-10 pub-card p-12 text-center text-sm text-[var(--color-text-secondary)]">
          No gallery items published yet.
        </div>
      ) : (
        <div className="mt-9 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 xl:gap-6">
          {filteredItems.map((item) => (
            <MotionCard key={item.id}>
              <figure
                onClick={() => setSelected(item)}
                onKeyDown={(e) => {
                  if (e.key === "Enter" || e.key === " ") {
                    e.preventDefault();
                    setSelected(item);
                  }
                }}
                tabIndex={0}
                role="button"
                aria-label={`Open ${item.title} preview`}
                className="pub-card pub-card-hover overflow-hidden cursor-pointer group h-full"
              >
                <div className="relative aspect-[16/10] w-full overflow-hidden bg-[var(--color-surface-secondary)]">
                  <img
                    src={assetUrl(item.image_url) ?? "/images/hero-jollof.jpg"}
                    alt={item.title}
                    loading="lazy"
                    className="h-full w-full object-cover transition-transform duration-500 group-hover:scale-105"
                  />
                  {item.category && (
                    <span className="sd-glass-chip absolute top-3 left-3 rounded-full px-3 py-1 text-[10px] font-bold uppercase tracking-widest text-[var(--color-text)]">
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
            </MotionCard>
          ))}
        </div>
      )}

      <AnimatePresence>
        {selected && (
          <div className="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-label={selected.title}>
            <motion.div
              initial={reduce ? false : { opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={reduce ? undefined : { opacity: 0 }}
              transition={{ duration: reduce ? 0 : 0.18 }}
              className="fixed inset-0 bg-black/75 backdrop-blur-sm"
              onClick={() => setSelected(null)}
            />
            <motion.div
              initial={reduce ? false : { opacity: 0, scale: 0.96, y: 12 }}
              animate={{ opacity: 1, scale: 1, y: 0 }}
              exit={reduce ? undefined : { opacity: 0, scale: 0.96, y: 12 }}
              transition={{ duration: reduce ? 0 : 0.22, ease: SD_EASE_OUT }}
              className="relative z-10 w-full max-w-3xl overflow-hidden rounded-3xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl"
            >
              <button
                type="button"
                onClick={() => setSelected(null)}
                aria-label="Close gallery preview"
                className="absolute right-4 top-4 z-10 grid h-10 w-10 place-items-center rounded-full bg-black/70 text-white border border-white/20 hover:bg-black/85"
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
                <h3 className="font-display mt-1 text-xl font-extrabold text-[var(--color-text)]">{selected.title}</h3>
                {selected.description && (
                  <p className="mt-2 text-sm text-[var(--color-text-secondary)]">{selected.description}</p>
                )}
              </div>
            </motion.div>
          </div>
        )}
      </AnimatePresence>
    </div>
  );
}
