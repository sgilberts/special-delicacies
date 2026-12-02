import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import {
  ArrowRight,
  CalendarDays,
  ChefHat,
  Clock,
  Flame,
  MapPin,
  ShieldCheck,
  Truck,
  UtensilsCrossed,
} from "lucide-react";
import HomepageHeroCarousel from "@/components/public/HomepageHeroCarousel";
import SectionHeading from "@/components/public/SectionHeading";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import api from "@/lib/api";
import { formatCedis, getSpiceTileAccent, resolveDishImage } from "@/lib/hospitality";
import type { ApiResponse, MenuCategory, MenuItem } from "@/types/api";

export default function HomePage() {
  const { content } = useRestaurantContent();
  const [featuredItems, setFeaturedItems] = useState<MenuItem[]>([]);

  useEffect(() => {
    api
      .get<ApiResponse<MenuCategory[]>>("/menu")
      .then((res) => {
        const categories = res.data?.data ?? [];
        const all = categories.flatMap((c) => c.available_items ?? []);
        const featured = all.filter((item) => item.is_featured);
        setFeaturedItems((featured.length > 0 ? featured : all).slice(0, 6));
      })
      .catch(() => setFeaturedItems([]));
  }, []);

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
              <Link
                key={ch.to}
                to={ch.to}
                className="pub-card pub-card-hover group p-6 flex flex-col justify-between no-underline"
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
            );
          })}
        </div>
      </section>

      {/* Signature Dishes */}
      {featuredItems.length > 0 && (
        <section className="border-y border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 py-14 md:py-18">
          <div className="max-w-[1440px] mx-auto px-4 md:px-6 lg:px-10">
            <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 mb-9">
              <SectionHeading
                eyebrow="Chef's Selection"
                title="Signature Dishes"
                subtitle="Crafted daily from market-fresh Ghanaian produce and house-roasted spice blends."
              />
              <Link to="/menu" className="btn-accent self-start md:self-auto">
                <UtensilsCrossed size={16} /> View Full Menu
              </Link>
            </div>

            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
              {featuredItems.map((item) => {
                const imgSrc = resolveDishImage(item.image_url, item.menu_category_id, item.slug);
                return (
                  <article
                    key={item.id}
                    className="pub-card pub-card-hover overflow-hidden flex flex-col justify-between"
                  >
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
                        <span className="tabular-nums absolute bottom-3 right-3 rounded-full bg-white/95 dark:bg-[#1E1916]/95 px-3 py-1 text-xs font-extrabold text-[var(--color-accent)] shadow-md">
                          {formatCedis(item.price)}
                        </span>
                        {item.preparation_time_minutes && (
                          <span className="absolute bottom-3 left-3 inline-flex items-center gap-1 rounded-full bg-black/60 px-2.5 py-1 text-[11px] font-semibold text-white backdrop-blur-xs">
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
                      <Link
                        to="/delivery"
                        className="inline-flex items-center gap-1 text-xs font-extrabold text-[var(--color-accent)] hover:underline no-underline shrink-0"
                      >
                        Order Dish <ArrowRight size={13} />
                      </Link>
                    </div>
                  </article>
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
