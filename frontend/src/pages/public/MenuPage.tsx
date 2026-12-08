import { useEffect, useMemo, useState } from "react";
import { Link } from "react-router-dom";
import { Clock, Flame, Search, ShoppingBag } from "lucide-react";
import SectionHeading from "@/components/public/SectionHeading";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import api from "@/lib/api";
import { formatCedis, resolveDishImage } from "@/lib/hospitality";
import type { ApiResponse, MenuCategory } from "@/types/api";

export default function MenuPage() {
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [activeCategory, setActiveCategory] = useState<number | "all">("all");
  const [search, setSearch] = useState("");

  useEffect(() => {
    api
      .get<ApiResponse<MenuCategory[]>>("/menu")
      .then((res) => setCategories(res.data?.data ?? []))
      .catch(() => setError("Unable to load the menu right now."))
      .finally(() => setLoading(false));
  }, []);

  const filteredCategories = useMemo(() => {
    const q = search.trim().toLowerCase();
    return categories
      .filter((cat) => activeCategory === "all" || cat.id === activeCategory)
      .map((cat) => ({
        ...cat,
        available_items: (cat.available_items ?? []).filter(
          (item) =>
            !q ||
            item.name.toLowerCase().includes(q) ||
            item.description.toLowerCase().includes(q) ||
            (item.dietary_tags ?? []).some((t) => t.toLowerCase().includes(q)),
        ),
      }))
      .filter((cat) => (cat.available_items ?? []).length > 0);
  }, [categories, activeCategory, search]);

  return (
    <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-8 md:py-12">
      <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 mb-6 md:mb-8">
        <SectionHeading
          eyebrow="Culinary Catalogue"
          title="Our Menu"
          subtitle="Prepared fresh to order for dine-in, takeaway, and home delivery across Accra."
        />
        <Link to="/delivery" className="btn-accent self-start md:self-auto">
          <ShoppingBag size={16} /> Order for Delivery
        </Link>
      </div>

      {/* Sticky mobile horizontal swipeable category filter & search bar */}
      <div className="sticky top-[60px] lg:top-[74px] z-20 mb-8 rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)]/95 backdrop-blur-md p-3.5 shadow-[var(--shadow-sm)] flex flex-col lg:flex-row gap-3 lg:items-center lg:justify-between">
        <div className="flex gap-2 overflow-x-auto no-scrollbar pb-0.5">
          <button
            type="button"
            onClick={() => setActiveCategory("all")}
            className={`shrink-0 rounded-full px-4 py-2 text-xs font-bold transition-all ${
              activeCategory === "all"
                ? "text-white shadow-sm"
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
              onClick={() => setActiveCategory(cat.id)}
              className={`shrink-0 rounded-full px-4 py-2 text-xs font-bold transition-all ${
                activeCategory === cat.id
                  ? "text-white shadow-sm"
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
              <span className="text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">
                {(cat.available_items ?? []).length} dishes
              </span>
            </div>

            <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
              {(cat.available_items ?? []).map((item) => {
                const imgSrc = resolveDishImage(item.image_url, item.menu_category_id, item.slug);
                return (
                  <article key={item.id} className="pub-card pub-card-hover overflow-hidden flex flex-col justify-between">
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
                        <span className="tabular-nums absolute bottom-3 right-3 rounded-full bg-white/95 dark:bg-[#1E1916]/95 px-3 py-1 text-xs font-extrabold text-[var(--color-accent)] shadow-md">
                          {formatCedis(item.price)}
                        </span>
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
                      <div className="flex items-center gap-3 ml-auto">
                        {item.preparation_time_minutes && (
                          <span className="inline-flex items-center gap-1 text-xs font-medium text-[var(--color-text-secondary)]">
                            <Clock size={13} /> ~{item.preparation_time_minutes} min
                          </span>
                        )}
                        <Link to="/delivery" className="text-xs font-extrabold text-[var(--color-accent)] hover:underline no-underline">
                          Order →
                        </Link>
                      </div>
                    </div>
                  </article>
                );
              })}
            </div>
          </section>
        ))}
      </div>
    </div>
  );
}
