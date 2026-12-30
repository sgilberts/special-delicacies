import { useEffect, useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { BookOpen, Clock, Flame, Minus, Plus, Search, ShoppingBag } from "lucide-react";
import { motion, useReducedMotion } from "framer-motion";
import SectionHeading from "@/components/public/SectionHeading";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import MenuBookletModal from "@/components/public/menu-booklet/MenuBookletModal";
import { MotionCard, SD_SPRING } from "@/components/ui/MotionPrimitives";
import api from "@/lib/api";
import { useOrderBag } from "@/lib/orderBag";
import { calculateBagSummary, formatCedis, resolveDishImage } from "@/lib/hospitality";
import type { ApiResponse, MenuCategory } from "@/types/api";

export default function MenuPage() {
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [activeCategory, setActiveCategory] = useState<number | "all">("all");
  const [activeDietary, setActiveDietary] = useState<string>("all");
  const [search, setSearch] = useState("");
  const [bookletOpen, setBookletOpen] = useState(false);
  const { lines, addItem, updateQuantity } = useOrderBag();
  const reduce = useReducedMotion();

  useEffect(() => {
    api
      .get<ApiResponse<MenuCategory[]>>("/menu")
      .then((res) => setCategories(res.data?.data ?? []))
      .catch(() => setError("Unable to load the menu right now."))
      .finally(() => setLoading(false));
  }, []);

  const dietaryTags = useMemo(() => {
    const tags = new Set<string>();
    for (const cat of categories) {
      for (const item of cat.available_items ?? []) {
        for (const tag of item.dietary_tags ?? []) tags.add(tag);
      }
    }
    return Array.from(tags);
  }, [categories]);

  const qtyByItemId = useMemo(() => {
    const map = new Map<number, number>();
    for (const line of lines) map.set(line.item.id, line.quantity);
    return map;
  }, [lines]);

  const bagSummary = useMemo(
    () => calculateBagSummary(lines.map((line) => ({ price: line.item.price, quantity: line.quantity }))),
    [lines],
  );

  const filteredCategories = useMemo(() => {
    const q = search.trim().toLowerCase();
    return categories
      .filter((cat) => activeCategory === "all" || cat.id === activeCategory)
      .map((cat) => ({
        ...cat,
        available_items: (cat.available_items ?? []).filter((item) => {
          const matchesQuery =
            !q ||
            item.name.toLowerCase().includes(q) ||
            item.description.toLowerCase().includes(q) ||
            (item.dietary_tags ?? []).some((t) => t.toLowerCase().includes(q));
          const matchesDiet =
            activeDietary === "all" || (item.dietary_tags ?? []).includes(activeDietary);
          return matchesQuery && matchesDiet;
        }),
      }))
      .filter((cat) => (cat.available_items ?? []).length > 0);
  }, [categories, activeCategory, activeDietary, search]);

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-8 md:py-12">
      <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 mb-6 md:mb-8">
        <SectionHeading
          eyebrow="Culinary Catalogue"
          title="Our Menu"
          subtitle="Prepared fresh to order for dine-in, takeaway, and home delivery across Accra."
        />
        <div className="flex flex-wrap items-center gap-3 self-start md:self-auto">
          <button
            type="button"
            onClick={() => setBookletOpen(true)}
            className="inline-flex min-h-[2.75rem] items-center justify-center gap-2 rounded-full border border-[var(--accent-border)] bg-[var(--color-surface)] px-4 py-2 text-sm font-bold text-[var(--color-accent)] shadow-[var(--shadow-sm)] transition-all hover:-translate-y-px hover:border-[var(--color-accent)] hover:bg-[var(--accent-bg)]"
          >
            <BookOpen size={16} aria-hidden="true" />
            Explore Our Menu
          </button>
          <Link to="/delivery" className="btn-accent">
            <ShoppingBag size={16} />
            {bagSummary.itemCount > 0 ? `Order Bag (${bagSummary.itemCount} · ${formatCedis(bagSummary.subtotal)})` : "Order for Delivery"}
          </Link>
        </div>
      </div>

      <MenuBookletModal
        open={bookletOpen}
        onClose={() => setBookletOpen(false)}
        categories={categories}
        loading={loading}
        error={error}
      />

      {/* Sticky horizontal swipeable category + dietary filter & search bar */}
      <div className="sd-glass-bar sticky top-[60px] lg:top-[74px] z-20 mb-8 rounded-2xl p-3.5 space-y-3">
        <div className="flex flex-col lg:flex-row gap-3 lg:items-center lg:justify-between">
          <div className="flex gap-2 overflow-x-auto no-scrollbar pb-0.5" role="tablist" aria-label="Menu categories">
            <button
              type="button"
              role="tab"
              aria-selected={activeCategory === "all"}
              onClick={() => setActiveCategory("all")}
              className={`shrink-0 min-h-[40px] rounded-full px-4 py-2 text-xs font-bold transition-all ${
                activeCategory === "all"
                  ? "text-[var(--color-on-accent)] shadow-sm"
                  : "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
              }`}
              style={activeCategory === "all" ? { background: "var(--gradient-sunset-spice)" } : undefined}
            >
              All Dishes
            </button>
            {categories.map((cat) => (
              <button
                key={cat.id}
                type="button"
                role="tab"
                aria-selected={activeCategory === cat.id}
                onClick={() => setActiveCategory(cat.id)}
                className={`shrink-0 min-h-[40px] rounded-full px-4 py-2 text-xs font-bold transition-all ${
                  activeCategory === cat.id
                    ? "text-[var(--color-on-accent)] shadow-sm"
                    : "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                }`}
                style={activeCategory === cat.id ? { background: "var(--gradient-sunset-spice)" } : undefined}
              >
                {cat.name}
              </button>
            ))}
          </div>

          <label className="relative w-full lg:w-72 shrink-0">
            <Search size={16} className="absolute left-3.5 top-3 text-[var(--color-text-secondary)]" />
            <input
              type="search"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search dishes or dietary tags…"
              className="pub-input !pl-10"
            />
          </label>
        </div>

        {dietaryTags.length > 0 && (
          <div className="flex items-center gap-2 overflow-x-auto no-scrollbar pt-1 border-t border-[var(--color-border)]/70">
            <span className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)] shrink-0">
              Dietary:
            </span>
            <button
              type="button"
              onClick={() => setActiveDietary("all")}
              className={`shrink-0 rounded-full px-3 py-1 text-[11px] font-bold transition-colors ${
                activeDietary === "all"
                  ? "bg-[var(--color-primary)] text-[var(--color-on-primary)]"
                  : "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]"
              }`}
            >
              All
            </button>
            {dietaryTags.map((tag) => (
              <button
                key={tag}
                type="button"
                onClick={() => setActiveDietary(tag === activeDietary ? "all" : tag)}
                className={`shrink-0 inline-flex items-center gap-1 rounded-full px-3 py-1 text-[11px] font-bold transition-colors ${
                  activeDietary === tag
                    ? "bg-[var(--color-primary)] text-[var(--color-on-primary)]"
                    : "bg-[var(--accent-bg)] text-[var(--color-accent)]"
                }`}
              >
                <Flame size={10} /> {tag}
              </button>
            ))}
          </div>
        )}
      </div>

      {loading && <LoadingSpinner message="Loading menu..." />}
      {error && (
        <p role="alert" className="rounded-2xl border border-rose-300 bg-rose-500/10 p-4 text-sm text-rose-700 dark:text-rose-300">
          {error}
        </p>
      )}

      {!loading && !error && filteredCategories.length === 0 && (
        <div className="pub-card p-12 text-center">
          <p className="text-sm font-medium text-[var(--color-text-secondary)]">No dishes matched your filter.</p>
        </div>
      )}

      <div className="space-y-12">
        {filteredCategories.map((cat) => (
          <section key={cat.id}>
            <div className="mb-5 flex flex-wrap items-baseline justify-between gap-2 border-b border-[var(--color-border)] pb-3">
              <div>
                <h2 className="font-display text-2xl font-extrabold text-[var(--color-text)]">{cat.name}</h2>
                {cat.description && <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{cat.description}</p>}
              </div>
              <span className="tabular-nums text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">
                {(cat.available_items ?? []).length} dishes
              </span>
            </div>

            {/* Four columns from laptop width up, two on a tablet, one on a phone. */}
            <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 xl:gap-6">
              {(cat.available_items ?? []).map((item) => {
                const imgSrc = resolveDishImage(item.image_url, item.menu_category_id, item.slug);
                const qty = qtyByItemId.get(item.id) ?? 0;
                return (
                  <MotionCard key={item.id} className="h-full">
                    <article className="pub-card pub-card-hover h-full overflow-hidden flex flex-col justify-between">
                      <div>
                        <div className="relative aspect-[16/10] w-full overflow-hidden bg-[var(--color-surface-secondary)]">
                          <img
                            src={imgSrc}
                            alt={item.name}
                            loading="lazy"
                            onError={(e) => {
                              (e.currentTarget as HTMLImageElement).src = "/images/hero-jollof.jpg";
                            }}
                            className="h-full w-full object-cover transition-transform duration-500 hover:scale-105"
                          />
                          <span className="tabular-nums absolute bottom-3 right-3 rounded-full bg-[var(--color-surface)]/95 px-3 py-1 text-xs font-extrabold text-[var(--color-accent)] shadow-md">
                            {formatCedis(item.price)}
                          </span>
                          {item.preparation_time_minutes && (
                            <span className="absolute bottom-3 left-3 inline-flex items-center gap-1 rounded-full bg-black/65 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur-xs">
                              <Clock size={11} /> ~{item.preparation_time_minutes} min
                            </span>
                          )}
                        </div>

                        <div className="p-5 pb-3">
                          <h3 className="font-display text-lg font-extrabold text-[var(--color-text)] leading-snug">
                            {item.name}
                          </h3>
                          <p className="mt-2 text-sm leading-relaxed text-[var(--color-text-secondary)]">
                            {item.description}
                          </p>
                        </div>
                      </div>

                      <div className="px-5 pb-5 pt-3 flex flex-wrap items-center justify-between gap-2 border-t border-[var(--color-border)]/70">
                        <div className="flex flex-wrap gap-1.5">
                          {(item.dietary_tags ?? []).map((tag) => (
                            <span
                              key={tag}
                              className="inline-flex items-center gap-1 rounded-full bg-[var(--accent-bg)] px-2.5 py-0.5 text-[11px] font-bold text-[var(--color-accent)]"
                            >
                              <Flame size={10} /> {tag}
                            </span>
                          ))}
                        </div>

                        <div className="ml-auto flex items-center gap-2">
                          {qty > 0 ? (
                            <div className="inline-flex items-center gap-1.5 rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-1">
                              <button
                                type="button"
                                onClick={() => updateQuantity(item.id, -1)}
                                aria-label={`Remove one ${item.name}`}
                                className="grid h-8 w-8 place-items-center rounded-full bg-[var(--color-surface)] text-[var(--color-text)]"
                              >
                                <Minus size={13} />
                              </button>
                              <span className="tabular-nums w-6 text-center text-xs font-extrabold text-[var(--color-text)]">
                                {qty}
                              </span>
                              <button
                                type="button"
                                onClick={() => updateQuantity(item.id, 1)}
                                aria-label={`Add one more ${item.name}`}
                                className="grid h-8 w-8 place-items-center rounded-full text-[var(--color-on-accent)]"
                                style={{ background: "var(--gradient-sunset-spice)" }}
                              >
                                <Plus size={13} />
                              </button>
                            </div>
                          ) : (
                            <motion.button
                              type="button"
                              whileTap={reduce ? undefined : { scale: 0.94 }}
                              transition={SD_SPRING}
                              onClick={() => addItem(item, 1)}
                              className="inline-flex min-h-[38px] items-center gap-1.5 rounded-full px-4 py-1.5 text-xs font-extrabold shadow-xs"
                              style={{ background: "var(--gradient-sunset-spice)", color: "var(--color-on-accent)" }}
                            >
                              <Plus size={13} /> Add to Bag
                            </motion.button>
                          )}
                        </div>
                      </div>
                    </article>
                  </MotionCard>
                );
              })}
            </div>
          </section>
        ))}
      </div>
    </div>
  );
}
