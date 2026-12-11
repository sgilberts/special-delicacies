import { useEffect, useMemo, useState } from "react";
import { Link } from "react-router-dom";
import {
  ArrowRight,
  CalendarDays,
  Check,
  ChefHat,
  Clock,
  Flame,
  MapPin,
  Plus,
  ShieldCheck,
  Truck,
  UtensilsCrossed,
} from "lucide-react";
import { motion, useReducedMotion } from "framer-motion";
import HomepageHeroCarousel from "@/components/public/HomepageHeroCarousel";
import SectionHeading from "@/components/public/SectionHeading";
import { MotionCard, SD_SPRING } from "@/components/ui/MotionPrimitives";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import api from "@/lib/api";
import { useOrderBag } from "@/lib/orderBag";
import { formatCedis, getSpiceTileAccent, resolveDishImage } from "@/lib/hospitality";
import type { ApiResponse, MenuCategory, MenuItem } from "@/types/api";

export default function HomePage() {
  const { content } = useRestaurantContent();
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [activeCategoryId, setActiveCategoryId] = useState<number | "all">("all");
  const [recentlyAddedId, setRecentlyAddedId] = useState<number | null>(null);
  const { lines, addItem } = useOrderBag();
  const reduce = useReducedMotion();

  useEffect(() => {
    api
      .get<ApiResponse<MenuCategory[]>>("/menu")
      .then((res) => {
        setCategories(res.data?.data ?? []);
      })
      .catch(() => setCategories([]));
  }, []);

  const qtyByItemId = useMemo(() => {
    const map = new Map<number, number>();
    for (const line of lines) map.set(line.item.id, line.quantity);
    return map;
  }, [lines]);

  const featuredItems = useMemo(() => {
    const pool =
      activeCategoryId === "all"
        ? categories.flatMap((c) => c.available_items ?? [])
        : categories.find((c) => c.id === activeCategoryId)?.available_items ?? [];
    if (activeCategoryId === "all") {
      const featured = pool.filter((item) => item.is_featured);
      return (featured.length > 0 ? featured : pool).slice(0, 6);
    }
    return pool.slice(0, 6);
  }, [categories, activeCategoryId]);

  const handleQuickAdd = (item: MenuItem) => {
    addItem(item, 1);
    setRecentlyAddedId(item.id);
    window.setTimeout(() => {
      setRecentlyAddedId((prev) => (prev === item.id ? null : prev));
    }, 1200);
  };

  const channels = [
    {
      to: "/delivery",
      icon: Truck,
      eyebrow: "Hot to your door",
      title: "Delivery & Takeaway",
      body: "Freshly prepared Ghanaian & Continental favourites dispatched across Accra zones with live tracking.",
      cta: "Order now",
      accentIndex: 0,
    },
    {
      to: "/reservations",
      icon: CalendarDays,
      eyebrow: "Dine with us",
      title: "Table & Venue Booking",
      body: "Reserve a candlelit dining table, Garden Terrace seating, or private whole-venue hosting.",
      cta: "Reserve table",
      accentIndex: 2,
    },
    {
      to: "/catering",
      icon: ChefHat,
      eyebrow: "Banquets & Offices",
      title: "Events & Catering",
      body: "Bespoke catering quotations for weddings, corporate weekly meal plans, and school nutrition kitchens.",
      cta: "Request quote",
      accentIndex: 1,
    },
  ];

  return (
    <div>
      <HomepageHeroCarousel
        slides={content.hero_items}
        title={content.hero_title || content.restaurant_name}
        subtitle={content.hero_subtitle}
        announcement={content.hero_announcement}
      />

      {/* Quick Service Channels */}
      <section className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-12 md:py-16">
        <div className="grid grid-cols-1 md:grid-cols-3 gap-5 md:gap-6">
          {channels.map((ch) => {
            const Icon = ch.icon;
            const tile = getSpiceTileAccent(ch.accentIndex);
            return (
              <MotionCard key={ch.to} className="h-full">
                <Link
                  to={ch.to}
                  className="pub-card pub-card-hover group h-full p-6 flex flex-col justify-between no-underline"
                >
                  <div>
                    <div className="flex items-center justify-between gap-3 mb-4">
                      <div className={`inline-flex h-12 w-12 items-center justify-center rounded-2xl border ${tile.bg} ${tile.text} ${tile.border}`}>
                        <Icon size={22} />
                      </div>
                      <span className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--color-text-secondary)]">
                        {ch.eyebrow}
                      </span>
                    </div>
                    <h2 className="font-display text-lg font-extrabold text-[var(--color-text)] group-hover:text-[var(--color-accent)] transition-colors">
                      {ch.title}
                    </h2>
                    <p className="mt-2 text-sm leading-relaxed text-[var(--color-text-secondary)]">
                      {ch.body}
                    </p>
                  </div>
                  <span className="mt-5 inline-flex items-center gap-1.5 text-sm font-bold text-[var(--color-accent)]">
                    {ch.cta} <ArrowRight size={15} className="transition-transform group-hover:translate-x-1" />
                  </span>
                </Link>
              </MotionCard>
            );
          })}
        </div>
      </section>

      {/* Signature Dishes & Category Discovery */}
      {categories.some((c) => (c.available_items ?? []).length > 0) && (
        <section className="border-y border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 py-14 md:py-18">
          <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10">
            <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 mb-6">
              <SectionHeading
                eyebrow="Chef's Selection"
                title="Signature Dishes"
                subtitle="Crafted daily from market-fresh Ghanaian produce and house-roasted spice blends."
              />
              <Link to="/menu" className="btn-accent self-start md:self-auto">
                <UtensilsCrossed size={16} /> View Full Menu
              </Link>
            </div>

            {/* Category Quick-Discovery Strip */}
            <div className="mb-8 flex items-center gap-2 overflow-x-auto no-scrollbar pb-1" role="tablist" aria-label="Dish categories">
              <button
                type="button"
                role="tab"
                aria-selected={activeCategoryId === "all"}
                onClick={() => setActiveCategoryId("all")}
                className={`shrink-0 min-h-[44px] rounded-full px-4 py-2 text-xs font-bold transition-all ${
                  activeCategoryId === "all"
                    ? "text-[var(--color-on-accent)] shadow-sm"
                    : "border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                }`}
                style={activeCategoryId === "all" ? { background: "var(--gradient-sunset-spice)" } : undefined}
              >
                Featured
              </button>
              {categories
                .filter((cat) => (cat.available_items ?? []).length > 0)
                .map((cat) => (
                  <button
                    key={cat.id}
                    type="button"
                    role="tab"
                    aria-selected={activeCategoryId === cat.id}
                    onClick={() => setActiveCategoryId(cat.id)}
                    className={`shrink-0 min-h-[44px] rounded-full px-4 py-2 text-xs font-bold transition-all ${
                      activeCategoryId === cat.id
                        ? "text-[var(--color-on-accent)] shadow-sm"
                        : "border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text-secondary)] hover:text-[var(--color-text)]"
                    }`}
                    style={activeCategoryId === cat.id ? { background: "var(--gradient-sunset-spice)" } : undefined}
                  >
                    {cat.name}
                  </button>
                ))}
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
              {featuredItems.map((item) => {
                const imgSrc = resolveDishImage(item.image_url, item.menu_category_id, item.slug);
                const inBagQty = qtyByItemId.get(item.id) ?? 0;
                const justAdded = recentlyAddedId === item.id;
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
                          <div className="absolute inset-x-0 bottom-0 h-16 bg-gradient-to-t from-black/65 to-transparent" />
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
                          <p className="mt-2 text-sm leading-relaxed text-[var(--color-text-secondary)] line-clamp-2">
                            {item.description}
                          </p>
                        </div>
                      </div>

                      <div className="px-5 pb-5 pt-3 flex items-center justify-between gap-2 border-t border-[var(--color-border)]/70">
                        <div className="flex flex-wrap gap-1.5">
                          {(item.dietary_tags ?? []).slice(0, 2).map((tag) => (
                            <span
                              key={tag}
                              className="inline-flex items-center gap-1 rounded-full bg-[var(--accent-bg)] px-2.5 py-0.5 text-[11px] font-bold text-[var(--color-accent)]"
                            >
                              <Flame size={10} /> {tag}
                            </span>
                          ))}
                        </div>
                        <motion.button
                          type="button"
                          whileTap={reduce ? undefined : { scale: 0.94 }}
                          transition={SD_SPRING}
                          onClick={() => handleQuickAdd(item)}
                          className="inline-flex min-h-[38px] items-center gap-1.5 rounded-full px-3.5 py-1.5 text-xs font-extrabold shadow-xs transition-all shrink-0"
                          style={{
                            background: justAdded || inBagQty > 0 ? "var(--gradient-sunset-spice)" : "var(--color-surface-secondary)",
                            color: justAdded || inBagQty > 0 ? "var(--color-on-accent)" : "var(--color-text)",
                            border: "1px solid var(--color-border)",
                          }}
                        >
                          {justAdded ? <Check size={13} /> : <Plus size={13} />}
                          {justAdded ? "Added" : inBagQty > 0 ? `In Bag (${inBagQty})` : "Add to Bag"}
                        </motion.button>
                      </div>
                    </article>
                  </MotionCard>
                );
              })}
            </div>
          </div>
        </section>
      )}

      {/* Hospitality Info & Heritage */}
      <section className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10 py-14 md:py-16">
        <div className="pub-card overflow-hidden p-6 sm:p-8 md:p-12 grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
          <div className="lg:col-span-6">
            <SectionHeading
              eyebrow="Our Heritage"
              title="Warm Hospitality, Every Day"
              subtitle={content.about_story}
            />
            <div className="mt-6 flex flex-wrap gap-3">
              <Link to="/track-order" className="btn-ghost">
                Track an Order
              </Link>
              <Link to="/account" className="btn-accent">
                Customer Portal
              </Link>
            </div>
          </div>

          <div className="lg:col-span-6 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] p-5">
              <span className="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-amber-500/15 text-amber-600 dark:text-amber-300 mb-3">
                <Clock size={18} />
              </span>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Opening Hours
              </p>
              <p className="mt-1 text-sm font-bold text-[var(--color-text)]">{content.opening_hours_days}</p>
            </div>
            <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] p-5">
              <span className="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-cyan-500/15 text-cyan-700 dark:text-cyan-300 mb-3">
                <MapPin size={18} />
              </span>
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                Accra Dining Room
              </p>
              <p className="mt-1 text-sm font-bold text-[var(--color-text)]">{content.restaurant_address}</p>
            </div>
            <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] p-5 sm:col-span-2 flex items-start gap-4">
              <span className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-emerald-500/15 text-emerald-700 dark:text-emerald-300">
                <ShieldCheck size={20} />
              </span>
              <div>
                <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
                  Our Promise
                </p>
                <p className="mt-1 text-sm font-bold text-[var(--color-text)]">{content.about_mission}</p>
              </div>
            </div>
          </div>
        </div>
      </section>
    </div>
  );
}
