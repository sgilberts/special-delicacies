import { useCallback, useEffect, useMemo, useRef, useState, type TouchEvent as ReactTouchEvent } from "react";
import { createPortal } from "react-dom";
import { useNavigate } from "react-router-dom";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import { ChevronLeft, ChevronRight, X } from "lucide-react";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import { SD_EASE_OUT } from "@/components/ui/MotionPrimitives";
import { useToast } from "@/components/ui/useToast";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";
import { FOCUSABLE_SELECTOR, nextFocusIndex } from "@/lib/dialogFocus";
import { buildBookletPages, countNumberedPages, toLeaves, type BookletMode, type BookletPage } from "@/lib/menuBooklet";
import { useOrderBag } from "@/lib/orderBag";
import type { MenuCategory, MenuItem } from "@/types/api";
import FlipBook from "./FlipBook";
import BookletPageView, { type BookletBranding } from "./MenuBookletPages";

const PAGE_RATIO = 1.42;
const SPREAD_MIN_WIDTH = 700;
const FALLBACK_COVER = "/images/hero-dining.jpg";

interface MenuBookletModalProps {
  open: boolean;
  onClose: () => void;
  categories: MenuCategory[];
  loading: boolean;
  error: string;
}

interface BookletDialogProps {
  onClose: () => void;
  categories: MenuCategory[];
  loading: boolean;
  error: string;
}

/**
 * The interactive restaurant menu booklet, opened over the public Menu page.
 *
 * It prints the same `/menu` payload the page renders, turns with a real 3D page
 * flip, and adds dishes to the existing delivery bag — no second cart, no
 * separate menu data.
 */
export default function MenuBookletModal({ open, onClose, categories, loading, error }: MenuBookletModalProps) {
  if (typeof document === "undefined") return null;

  return createPortal(
    <AnimatePresence>
      {open && (
        <BookletDialog
          key="menu-booklet"
          onClose={onClose}
          categories={categories}
          loading={loading}
          error={error}
        />
      )}
    </AnimatePresence>,
    document.body,
  );
}

function BookletDialog({ onClose, categories, loading, error }: BookletDialogProps) {
  const reduceMotion = useReducedMotion();
  const navigate = useNavigate();
  const { content } = useRestaurantContent();
  const { lines, addItem } = useOrderBag();
  const { success } = useToast();

  const pages = useMemo(() => buildBookletPages(categories), [categories]);
  const total = useMemo(() => countNumberedPages(pages), [pages]);
  const [rightKey, setRightKey] = useState(() => pages[0]?.key ?? "cover");
  const [justAddedId, setJustAddedId] = useState<number | null>(null);
  const [box, setBox] = useState({ width: 0, height: 0 });

  const stageRef = useRef<HTMLDivElement | null>(null);
  const dialogRef = useRef<HTMLDivElement | null>(null);
  const closeRef = useRef<HTMLButtonElement | null>(null);
  const touchStartRef = useRef<{ x: number; y: number } | null>(null);
  const suppressClickRef = useRef(false);

  const mode: BookletMode = box.width >= SPREAD_MIN_WIDTH ? "spread" : "single";
  const leaves = useMemo(() => toLeaves(pages, mode), [pages, mode]);

  // The turned leaf is derived from the page showing on the right, so resizing
  // across the single/spread breakpoint keeps the reader on the same page.
  const turned = useMemo(() => {
    const direct = leaves.findIndex((leaf) => leaf.front.key === rightKey);
    if (direct >= 0) return direct;
    const order = pages.findIndex((page) => page.key === rightKey);
    for (let index = 0; index < leaves.length; index += 1) {
      if (pages.indexOf(leaves[index].front) >= order) return index;
    }
    return Math.max(0, leaves.length - 1);
  }, [leaves, pages, rightKey]);

  const lastTurned = Math.max(0, leaves.length - 1);

  const branding: BookletBranding = useMemo(() => {
    const heroImage = content.hero_items?.[0]?.image_url ?? content.gallery_items?.[0]?.image_url ?? null;
    return {
      name: content.restaurant_name || "Special Delicacies",
      logoUrl: assetUrl(content.restaurant_logo),
      coverImage: assetUrl(heroImage) ?? FALLBACK_COVER,
      tagline: content.hero_subtitle || content.hero_announcement,
      hours: content.opening_hours_days || content.operating_hours,
    };
  }, [content]);

  const quantityByItemId = useMemo(() => {
    const map = new Map<number, number>();
    for (const line of lines) map.set(line.item.id, line.quantity);
    return map;
  }, [lines]);

  const next = useCallback(() => {
    setRightKey((current) => {
      const index = leaves.findIndex((leaf) => leaf.front.key === current);
      const target = Math.min(lastTurned, Math.max(0, index) + 1);
      return leaves[target]?.front.key ?? current;
    });
  }, [leaves, lastTurned]);

  const prev = useCallback(() => {
    setRightKey((current) => {
      const index = leaves.findIndex((leaf) => leaf.front.key === current);
      const target = Math.max(0, Math.max(0, index) - 1);
      return leaves[target]?.front.key ?? current;
    });
  }, [leaves]);

  const nextFromPage = useCallback(() => {
    if (suppressClickRef.current) return;
    next();
  }, [next]);

  const prevFromPage = useCallback(() => {
    if (suppressClickRef.current) return;
    prev();
  }, [prev]);

  const handleAdd = useCallback(
    (item: MenuItem) => {
      if (suppressClickRef.current || item.is_available === false) return;
      addItem(item, 1);
      setJustAddedId(item.id);
      success(`${item.name} added to your order.`);
    },
    [addItem, success],
  );

  const orderNow = useCallback(() => {
    onClose();
    navigate("/delivery");
  }, [navigate, onClose]);

  useEffect(() => {
    if (justAddedId === null) return;
    const timer = window.setTimeout(() => setJustAddedId(null), 1400);
    return () => window.clearTimeout(timer);
  }, [justAddedId]);

  useEffect(() => {
    const node = stageRef.current;
    if (!node) return;
    const measure = () => setBox({ width: node.clientWidth, height: node.clientHeight });
    measure();
    const observer = new ResizeObserver(measure);
    observer.observe(node);
    return () => observer.disconnect();
  }, []);

  // Lock the page behind the booklet, keep focus inside it, and hand focus back
  // to the button that opened it when it closes.
  useEffect(() => {
    const opener = document.activeElement as HTMLElement | null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    const focusTimer = window.setTimeout(() => closeRef.current?.focus(), 40);
    return () => {
      window.clearTimeout(focusTimer);
      document.body.style.overflow = previousOverflow;
      opener?.focus?.();
    };
  }, []);

  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        onClose();
        return;
      }
      if (event.key === "ArrowRight") {
        event.preventDefault();
        next();
        return;
      }
      if (event.key === "ArrowLeft") {
        event.preventDefault();
        prev();
        return;
      }
      if (event.key !== "Tab") return;
      const node = dialogRef.current;
      if (!node) return;
      const focusables = Array.from(node.querySelectorAll<HTMLElement>(FOCUSABLE_SELECTOR)).filter(
        (element) => element.offsetParent !== null,
      );
      if (focusables.length === 0) return;
      const index = nextFocusIndex(
        focusables.length,
        focusables.indexOf(document.activeElement as HTMLElement),
        event.shiftKey,
      );
      if (index >= 0) {
        event.preventDefault();
        focusables[index]?.focus();
      }
    };
    window.addEventListener("keydown", onKeyDown);
    return () => window.removeEventListener("keydown", onKeyDown);
  }, [onClose, next, prev]);

  const onTouchStart = (event: ReactTouchEvent) => {
    const touch = event.touches[0];
    touchStartRef.current = touch ? { x: touch.clientX, y: touch.clientY } : null;
  };

  const onTouchEnd = (event: ReactTouchEvent) => {
    const start = touchStartRef.current;
    touchStartRef.current = null;
    const touch = event.changedTouches[0];
    if (!start || !touch) return;
    const dx = touch.clientX - start.x;
    const dy = touch.clientY - start.y;
    if (Math.abs(dx) < 55 || Math.abs(dx) < Math.abs(dy) * 1.4) return;
    // A swipe must never double as a tap on an Add button underneath it.
    suppressClickRef.current = true;
    window.setTimeout(() => {
      suppressClickRef.current = false;
    }, 450);
    if (dx < 0) next();
    else prev();
  };

  const availWidth = Math.max(180, box.width - 8);
  const availHeight = Math.max(240, box.height - 8);
  const pageWidth = Math.min(
    mode === "spread" ? availWidth / 2 : availWidth,
    availHeight / PAGE_RATIO,
    mode === "spread" ? 520 : 460,
  );
  const pageHeight = pageWidth * PAGE_RATIO;
  // Keeps dish names and prices readable on a phone without overflowing a spread.
  const fontSize = Math.min(16, Math.max(12, pageWidth * 0.042));

  const renderPage = (page: BookletPage) => (
    <BookletPageView
      page={page}
      total={total}
      branding={branding}
      quantityByItemId={quantityByItemId}
      justAddedId={justAddedId}
      onAdd={handleAdd}
      onOrderNow={orderNow}
    />
  );

  const hasMenu = pages.some((page) => page.kind === "category");
  const ready = !loading && !error && hasMenu && box.width > 0;

  return (
    <motion.div
      className="fixed inset-0 z-[95] flex items-center justify-center p-2 sm:p-4 md:p-6"
      initial={{ opacity: 0 }}
      animate={{ opacity: 1 }}
      exit={{ opacity: 0 }}
      transition={{ duration: reduceMotion ? 0 : 0.2 }}
    >
      <div
        className="absolute inset-0 bg-[rgba(22,15,10,0.74)] backdrop-blur-sm"
        onClick={onClose}
        aria-hidden="true"
      />
      <motion.div
        ref={dialogRef}
        role="dialog"
        aria-modal="true"
        aria-labelledby="menu-booklet-title"
        className="relative flex h-[min(94dvh,920px)] w-[min(1200px,100%)] flex-col overflow-hidden rounded-[20px] border border-[var(--color-border)] bg-[var(--color-surface)] shadow-[0_40px_90px_-30px_rgba(0,0,0,0.7)]"
        initial={reduceMotion ? { opacity: 0 } : { opacity: 0, scale: 0.94, y: 22 }}
        animate={{ opacity: 1, scale: 1, y: 0 }}
        exit={reduceMotion ? { opacity: 0 } : { opacity: 0, scale: 0.96, y: 14 }}
        transition={{ duration: reduceMotion ? 0 : 0.3, ease: SD_EASE_OUT }}
      >
        <header className="flex items-center justify-between gap-3 border-b border-[var(--color-border)] px-4 py-2.5">
          <div className="min-w-0">
            <p className="text-[10px] font-bold uppercase tracking-[0.24em] text-[var(--color-accent)]">
              Digital Menu
            </p>
            <h2
              id="menu-booklet-title"
              className="truncate font-display text-sm font-extrabold text-[var(--color-text)]"
            >
              {branding.name}
            </h2>
          </div>
          <button
            ref={closeRef}
            type="button"
            onClick={onClose}
            aria-label="Close the menu booklet"
            className="grid h-11 w-11 shrink-0 place-items-center rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)]"
          >
            <X size={18} aria-hidden="true" />
          </button>
        </header>

        <div
          ref={stageRef}
          className="relative grid min-h-0 flex-1 place-items-center overflow-hidden px-2 py-2 sm:py-3"
          onTouchStart={onTouchStart}
          onTouchEnd={onTouchEnd}
        >
          {loading && <LoadingSpinner message="Printing the menu…" />}
          {!loading && error && (
            <p role="alert" className="max-w-sm px-4 text-center text-sm text-[var(--color-text-secondary)]">
              {error}
            </p>
          )}
          {!loading && !error && !hasMenu && (
            <p className="max-w-sm px-4 text-center text-sm text-[var(--color-text-secondary)]">
              The menu is being updated. Please check back shortly.
            </p>
          )}
          {ready && (
            <FlipBook
              pages={pages}
              turned={turned}
              mode={mode}
              pageWidth={pageWidth}
              pageHeight={pageHeight}
              fontSize={fontSize}
              reduceMotion={Boolean(reduceMotion)}
              onNext={nextFromPage}
              onPrev={prevFromPage}
              renderPage={renderPage}
            />
          )}
        </div>

        <div className="flex items-center justify-between gap-2 border-t border-[var(--color-border)] px-3 py-2.5">
          <button
            type="button"
            onClick={prev}
            disabled={turned === 0}
            aria-label="Previous page"
            className="inline-flex min-h-[40px] items-center gap-1.5 rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3.5 py-1.5 text-xs font-bold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)] disabled:cursor-not-allowed disabled:opacity-40"
          >
            <ChevronLeft size={16} aria-hidden="true" />
            <span className="hidden sm:inline">Previous</span>
          </button>
          <p className="hidden text-center text-[11px] font-semibold text-[var(--color-text-secondary)] sm:block">
            Tap a page, swipe, or use the arrow keys to turn
          </p>
          <button
            type="button"
            onClick={next}
            disabled={turned >= lastTurned}
            aria-label="Next page"
            className="inline-flex min-h-[40px] items-center gap-1.5 rounded-full px-3.5 py-1.5 text-xs font-extrabold text-[var(--color-on-accent)] shadow-xs disabled:cursor-not-allowed disabled:opacity-40"
            style={{ background: "var(--gradient-sunset-spice)" }}
          >
            <span className="hidden sm:inline">Next</span>
            <ChevronRight size={16} aria-hidden="true" />
          </button>
        </div>
      </motion.div>
    </motion.div>
  );
}
