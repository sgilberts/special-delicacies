import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import type { KeyboardEvent } from "react";
import { Link } from "react-router-dom";
import { ArrowRight, ChevronLeft, ChevronRight, Flame, Sparkles, UtensilsCrossed } from "lucide-react";
import { AnimatePresence, motion } from "framer-motion";
import type { WebsiteGalleryItem } from "@/types/api";
import { assetUrl } from "@/lib/assetUrl";
import { SD_EASE_OUT, SD_SPRING } from "@/components/ui/MotionPrimitives";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import Tooltip from "@/components/ui/Tooltip";

type Props = {
  slides: WebsiteGalleryItem[];
  title: string;
  subtitle: string;
  announcement: string;
};

export default function HomepageHeroCarousel({ slides, title, subtitle, announcement }: Props) {
  const restaurantName = useRestaurantName();
  const activeSlides = useMemo(
    () => slides.filter((slide) => slide.image_url && slide.is_published !== false && slide.hero_active !== false),
    [slides],
  );
  const [index, setIndex] = useState(0);
  const [loaded, setLoaded] = useState(false);
  const [imageFailed, setImageFailed] = useState(false);
  const [pointerPaused, setPointerPaused] = useState(false);
  const [focusPaused, setFocusPaused] = useState(false);
  const [manualPaused, setManualPaused] = useState(false);
  const [visible, setVisible] = useState(() => typeof document === "undefined" || !document.hidden);
  const [reducedMotion, setReducedMotion] = useState(false);
  const touchStartX = useRef<number | null>(null);
  const current = activeSlides[index];

  useEffect(() => {
    const media = window.matchMedia("(prefers-reduced-motion: reduce)");
    const sync = () => setReducedMotion(media.matches);
    sync();
    media.addEventListener("change", sync);
    return () => media.removeEventListener("change", sync);
  }, []);

  useEffect(() => {
    const sync = () => setVisible(!document.hidden);
    document.addEventListener("visibilitychange", sync);
    return () => document.removeEventListener("visibilitychange", sync);
  }, []);

  useEffect(() => {
    setIndex((value) => (activeSlides.length ? value % activeSlides.length : 0));
  }, [activeSlides.length]);

  useEffect(() => {
    setLoaded(false);
    setImageFailed(false);
  }, [current?.id]);

  const move = useCallback(
    (delta: number, manual = true) => {
      if (activeSlides.length < 2) return;
      setIndex((value) => (value + delta + activeSlides.length) % activeSlides.length);
      if (manual) {
        setManualPaused(true);
        window.setTimeout(() => setManualPaused(false), 5000);
      }
    },
    [activeSlides.length],
  );

  useEffect(() => {
    if (activeSlides.length < 2 || reducedMotion || !visible || pointerPaused || focusPaused || manualPaused) return;
    const timer = window.setInterval(() => move(1, false), 7000);
    return () => window.clearInterval(timer);
  }, [activeSlides.length, focusPaused, manualPaused, move, pointerPaused, reducedMotion, visible]);

  useEffect(() => {
    if (activeSlides.length < 2) return;
    const next = activeSlides[(index + 1) % activeSlides.length];
    const src = assetUrl(next?.image_url ?? null);
    if (!src) return;
    const image = new Image();
    image.src = src;
  }, [activeSlides, index]);

  const handleKeyDown = (event: KeyboardEvent<HTMLElement>) => {
    if (event.key === "ArrowLeft") {
      event.preventDefault();
      move(-1);
    }
    if (event.key === "ArrowRight") {
      event.preventDefault();
      move(1);
    }
  };

  return (
    <section
      aria-label="Featured restaurant images"
      aria-roledescription={activeSlides.length > 1 ? "carousel" : undefined}
      tabIndex={activeSlides.length > 1 ? 0 : undefined}
      onKeyDown={handleKeyDown}
      onMouseEnter={() => setPointerPaused(true)}
      onMouseLeave={() => setPointerPaused(false)}
      onFocus={() => setFocusPaused(true)}
      onBlur={(event) => {
        if (!event.currentTarget.contains(event.relatedTarget as Node | null)) setFocusPaused(false);
      }}
      onTouchStart={(event) => {
        touchStartX.current = event.changedTouches[0]?.clientX ?? null;
      }}
      onTouchEnd={(event) => {
        if (touchStartX.current === null) return;
        const delta = event.changedTouches[0].clientX - touchStartX.current;
        if (Math.abs(delta) > 45) move(delta < 0 ? 1 : -1);
        touchStartX.current = null;
      }}
      className="relative isolate flex min-h-[clamp(460px,72vh,680px)] w-full items-end lg:items-center overflow-hidden bg-[#14110F] px-4 md:px-10 text-left"
    >
      <AnimatePresence mode="sync" initial={false}>
        {current && !imageFailed ? (
          <motion.img
            key={current.id}
            src={assetUrl(current.image_url ?? null) ?? "/images/hero-jollof.jpg"}
            alt={current.title || `${restaurantName} signature dish`}
            fetchPriority={index === 0 ? "high" : "low"}
            loading="eager"
            decoding="async"
            initial={reducedMotion ? false : { opacity: 0, scale: 1.04 }}
            animate={{ opacity: loaded ? 1 : 0.95, scale: 1.01 }}
            exit={reducedMotion ? undefined : { opacity: 0 }}
            transition={{ duration: 0.55, ease: SD_EASE_OUT }}
            onLoad={() => setLoaded(true)}
            onError={() => setImageFailed(true)}
            className="absolute inset-0 z-0 h-full w-full object-cover"
          />
        ) : (
          <img
            src="/images/hero-jollof.jpg"
            alt={`${restaurantName} signature Jollof dish`}
            className="absolute inset-0 z-0 h-full w-full object-cover opacity-95"
          />
        )}
      </AnimatePresence>

      {/* Warm culinary scrim preserving vibrant dish colors behind crisp white typography */}
      <div className="absolute inset-0 z-0 bg-gradient-to-t lg:bg-gradient-to-r from-[#140E0B]/92 via-[#140E0B]/60 to-[#140E0B]/25" />

      <div className="relative z-10 mx-auto grid w-full max-w-[1440px] grid-cols-1 lg:grid-cols-12 items-end lg:items-center gap-8 pb-16 pt-20 lg:py-24">
        <div className="lg:col-span-7 flex flex-col items-start">
          {announcement && (
            <span className="mb-4 inline-flex items-center gap-2 rounded-full border border-white/25 bg-white/10 px-4 py-1.5 text-[11px] font-bold uppercase tracking-[0.2em] text-[#F5D293] backdrop-blur-md">
              <Sparkles size={13} className="text-[#F5A623]" aria-hidden="true" />
              {announcement}
            </span>
          )}
          <h1 className="font-display mb-4 text-3xl font-extrabold leading-[1.08] tracking-tight text-white sm:text-5xl md:text-6xl">
            {title}
          </h1>
          <p className="mb-7 max-w-2xl text-sm leading-relaxed text-white/90 sm:text-lg md:text-xl">
            {current?.description || subtitle}
          </p>

          <div className="flex flex-wrap items-center gap-3 w-full sm:w-auto">
            <motion.div whileHover={reducedMotion ? undefined : { y: -2 }} whileTap={reducedMotion ? undefined : { scale: 0.96 }} transition={SD_SPRING}>
              {current?.hero_cta_text && current.hero_cta_url ? (
                <Link to={current.hero_cta_url} className="btn-accent min-h-[46px]">
                  {current.hero_cta_text}
                  <ArrowRight size={16} />
                </Link>
              ) : (
                <Link to="/menu" className="btn-accent min-h-[46px]">
                  Explore Our Menu
                  <ArrowRight size={16} />
                </Link>
              )}
            </motion.div>
            <motion.div whileHover={reducedMotion ? undefined : { y: -2 }} whileTap={reducedMotion ? undefined : { scale: 0.96 }} transition={SD_SPRING}>
              <Link
                to="/delivery"
                className="inline-flex min-h-[46px] items-center gap-2 rounded-full border border-white/40 bg-white/10 px-6 py-2.5 text-sm font-bold text-white backdrop-blur-md transition-all hover:border-white hover:bg-white/20 no-underline"
              >
                Order Delivery
              </Link>
            </motion.div>
          </div>
        </div>

        {/* Floating Glass Highlight Card (Desktop / Large Screens) */}
        <div className="hidden lg:flex lg:col-span-5 justify-end">
          <div className="w-full max-w-sm rounded-3xl border border-white/20 bg-black/45 p-5 text-white backdrop-blur-xl shadow-2xl space-y-3">
            <div className="flex items-center justify-between gap-2">
              <span className="inline-flex items-center gap-1.5 rounded-full bg-white/15 px-3 py-1 text-[11px] font-bold uppercase tracking-wider text-[#F5D293]">
                <Flame size={12} className="text-[#FF8A3D]" aria-hidden="true" />
                {current?.category || "Accra Culinary Pass"}
              </span>
              <span className="text-[11px] font-semibold text-white/75">Fresh Daily</span>
            </div>
            <p className="font-display text-lg font-extrabold leading-snug">
              {current?.title || "Charcoal Grill, Smoky Jollof & Heritage Soups"}
            </p>
            <div className="flex items-center justify-between pt-1 border-t border-white/15 text-xs text-white/85">
              <span className="inline-flex items-center gap-1.5">
                <UtensilsCrossed size={14} className="text-[#D8AA65]" aria-hidden="true" />
                Dine-in · Delivery · Catering
              </span>
              <Link to="/reservations" className="font-bold text-[#F5D293] hover:underline no-underline">
                Book Table →
              </Link>
            </div>
          </div>
        </div>
      </div>

      {activeSlides.length > 1 && (
        <>
          <Tooltip label="Show previous featured image">
            <button
              type="button"
              aria-label="Previous featured image"
              onClick={() => move(-1)}
              className="hidden sm:grid absolute left-5 top-1/2 z-20 h-11 w-11 -translate-y-1/2 place-items-center rounded-full border border-white/35 bg-black/35 text-white backdrop-blur-md transition hover:bg-black/60"
            >
              <ChevronLeft aria-hidden="true" />
            </button>
          </Tooltip>
          <Tooltip label="Show next featured image">
            <button
              type="button"
              aria-label="Next featured image"
              onClick={() => move(1)}
              className="hidden sm:grid absolute right-5 top-1/2 z-20 h-11 w-11 -translate-y-1/2 place-items-center rounded-full border border-white/35 bg-black/35 text-white backdrop-blur-md transition hover:bg-black/60"
            >
              <ChevronRight aria-hidden="true" />
            </button>
          </Tooltip>
          <div className="absolute bottom-5 left-1/2 z-20 flex -translate-x-1/2 gap-2" role="group" aria-label="Choose featured image">
            {activeSlides.map((slide, slideIndex) => (
              <Tooltip key={slide.id} label={`Show image ${slideIndex + 1} of ${activeSlides.length}`}>
                <button
                  type="button"
                  aria-label={`Show image ${slideIndex + 1} of ${activeSlides.length}`}
                  aria-current={slideIndex === index ? "true" : undefined}
                  onClick={() => {
                    setIndex(slideIndex);
                    setManualPaused(true);
                    window.setTimeout(() => setManualPaused(false), 5000);
                  }}
                  className={`h-2.5 rounded-full transition-all ${
                    slideIndex === index ? "w-8 bg-[#F5A623]" : "w-2.5 bg-white/45 hover:bg-white/80"
                  }`}
                />
              </Tooltip>
            ))}
          </div>
        </>
      )}
      {current && (
        <span className="sr-only" aria-live="polite">
          Featured image {index + 1} of {activeSlides.length}: {current.title}
        </span>
      )}
    </section>
  );
}
