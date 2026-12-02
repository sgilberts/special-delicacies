import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import type { KeyboardEvent } from "react";
import { Link } from "react-router-dom";
import { ChevronLeft, ChevronRight } from "lucide-react";
import type { WebsiteGalleryItem } from "@/types/api";
import { assetUrl } from "@/lib/assetUrl";

type Props = {
  slides: WebsiteGalleryItem[];
  title: string;
  subtitle: string;
  announcement: string;
};

export default function HomepageHeroCarousel({ slides, title, subtitle, announcement }: Props) {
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
    setIndex((value) => activeSlides.length ? value % activeSlides.length : 0);
  }, [activeSlides.length]);

  useEffect(() => {
    setLoaded(false);
    setImageFailed(false);
  }, [current?.id]);

  const move = useCallback((delta: number, manual = true) => {
    if (activeSlides.length < 2) return;
    setIndex((value) => (value + delta + activeSlides.length) % activeSlides.length);
    if (manual) {
      setManualPaused(true);
      window.setTimeout(() => setManualPaused(false), 5000);
    }
  }, [activeSlides.length]);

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
    if (event.key === "ArrowLeft") { event.preventDefault(); move(-1); }
    if (event.key === "ArrowRight") { event.preventDefault(); move(1); }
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
      onBlur={(event) => { if (!event.currentTarget.contains(event.relatedTarget as Node | null)) setFocusPaused(false); }}
      onTouchStart={(event) => { touchStartX.current = event.changedTouches[0]?.clientX ?? null; }}
      onTouchEnd={(event) => {
        if (touchStartX.current === null) return;
        const delta = event.changedTouches[0].clientX - touchStartX.current;
        if (Math.abs(delta) > 45) move(delta < 0 ? 1 : -1);
        touchStartX.current = null;
      }}
      className="relative isolate flex min-h-[clamp(440px,72vh,780px)] w-full items-center justify-center overflow-hidden bg-[#221812] px-4 text-center"
    >
      {current && !imageFailed && (
        <img
          key={current.id}
          src={assetUrl(current.image_url ?? null) ?? undefined}
          alt=""
          aria-hidden="true"
          fetchPriority={index === 0 ? "high" : "low"}
          loading={index === 0 ? "eager" : "lazy"}
          decoding="async"
          onLoad={() => setLoaded(true)}
          onError={() => setImageFailed(true)}
          className={`absolute inset-0 z-0 h-full w-full object-cover transition-opacity duration-700 ${loaded ? "opacity-100" : "opacity-0"}`}
        />
      )}
      <div className="absolute inset-0 z-0 bg-gradient-to-b from-black/45 via-black/55 to-black/85" />
      <div className="relative z-10 mx-auto flex w-full max-w-4xl flex-col items-center py-20 md:py-28">
        {announcement && <span className="mb-4 inline-block text-[11px] font-bold uppercase tracking-[0.24em] text-[var(--brand-gold)] md:text-xs">{announcement}</span>}
        <h1 className="sd-on-dark mb-4 font-display text-[34px] font-extrabold leading-[1.08] tracking-[-1px] text-white sm:text-[46px] md:text-[60px]">{title}</h1>
        <p className="mb-8 max-w-2xl text-[15px] leading-relaxed text-white/85 sm:text-lg md:text-xl">{current?.description || subtitle}</p>
        <div className="flex flex-wrap items-center justify-center gap-3">
          {current?.hero_cta_text && current.hero_cta_url ? (
            <Link to={current.hero_cta_url} className="sd-btn sd-btn--primary sd-btn--lg">{current.hero_cta_text}</Link>
          ) : <Link to="/menu" className="sd-btn sd-btn--primary sd-btn--lg">Explore Our Menu</Link>}
          <Link to="/about" className="sd-btn sd-btn--lg border-white/60 bg-white/10 text-white backdrop-blur-sm hover:bg-white/20">About Us</Link>
        </div>
      </div>
      {activeSlides.length > 1 && (
        <>
          <button type="button" aria-label="Previous featured image" onClick={() => move(-1)} className="absolute left-3 top-1/2 z-20 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-full border border-white/60 bg-black/35 text-white transition hover:bg-black/60 sm:left-6">
            <ChevronLeft aria-hidden="true" />
          </button>
          <button type="button" aria-label="Next featured image" onClick={() => move(1)} className="absolute right-3 top-1/2 z-20 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-full border border-white/60 bg-black/35 text-white transition hover:bg-black/60 sm:right-6">
            <ChevronRight aria-hidden="true" />
          </button>
          <div className="absolute bottom-5 left-1/2 z-20 flex -translate-x-1/2 gap-2" role="group" aria-label="Choose featured image">
            {activeSlides.map((slide, slideIndex) => (
              <button key={slide.id} type="button" aria-label={`Show image ${slideIndex + 1} of ${activeSlides.length}`} aria-current={slideIndex === index ? "true" : undefined} onClick={() => { setIndex(slideIndex); setManualPaused(true); window.setTimeout(() => setManualPaused(false), 5000); }} className={`h-3 rounded-full border border-white transition-all ${slideIndex === index ? "w-8 bg-white" : "w-3 bg-white/35 hover:bg-white/70"}`} />
            ))}
          </div>
        </>
      )}
      {current && <span className="sr-only" aria-live="polite">Featured image {index + 1} of {activeSlides.length}: {current.title}</span>}
    </section>
  );
}
