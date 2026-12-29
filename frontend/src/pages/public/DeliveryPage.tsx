import { useEffect, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import { ArrowLeft, ChevronUp, Clock, MapPin, Minus, PackageSearch, Plus, ShoppingBag, Trash2, X } from "lucide-react";
import api from "@/lib/api";
import ThemeToggle from "@/components/public/ThemeToggle";
import { MotionCard, MotionPage, SD_EASE_OUT, SD_SPRING, useSwipeDismiss } from "@/components/ui/MotionPrimitives";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import Tooltip from "@/components/ui/Tooltip";
import { calculateBagSummary, formatCedis, resolveDishImage } from "@/lib/hospitality";
import { ORDER_BAG_EVENT, readOrderBag, writeOrderBag, type OrderBagLine } from "@/lib/orderBag";
import type { ApiResponse, DeliveryZone, MenuCategory, MenuItem } from "@/types/api";

export default function DeliveryPage() {
  const navigate = useNavigate();
  const restaurantName = useRestaurantName();
  const reduce = useReducedMotion();
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [activeCatId, setActiveCatId] = useState<number | "all">("all");
  const [sheetOpen, setSheetOpen] = useState(false);
  const [cart, setCart] = useState<OrderBagLine[]>(readOrderBag);

  const closeSheet = () => setSheetOpen(false);
  const onSheetDragEnd = useSwipeDismiss("y", closeSheet, 95);

  useEffect(() => {
    api.get<ApiResponse<MenuCategory[]>>("/menu").then((res) => setCategories(res.data?.data ?? [])).catch(() => undefined);
    api.get<ApiResponse<DeliveryZone[]>>("/delivery-zones").then((res) => setZones(res.data?.data ?? [])).catch(() => undefined);
  }, []);

  useEffect(() => {
    writeOrderBag(cart);
  }, [cart]);

  // Keep the page in step when the header's bag pane edits the same bag.
  useEffect(() => {
    const sync = () => {
      setCart((prev) => {
        const next = readOrderBag();
        return JSON.stringify(prev) === JSON.stringify(next) ? prev : next;
      });
    };
    window.addEventListener(ORDER_BAG_EVENT, sync);
    window.addEventListener("storage", sync);
    return () => {
      window.removeEventListener(ORDER_BAG_EVENT, sync);
      window.removeEventListener("storage", sync);
    };
  }, []);

  const add = (item: MenuItem) => {
    setCart((prev) => {
      const existing = prev.find((line) => line.item.id === item.id);
      if (existing) {
        return prev.map((line) => (line.item.id === item.id ? { ...line, quantity: line.quantity + 1 } : line));
      }
      return [...prev, { item, quantity: 1 }];
    });
  };

  const updateQty = (itemId: number, delta: number) => {
    setCart((prev) =>
      prev
        .map((line) => (line.item.id === itemId ? { ...line, quantity: line.quantity + delta } : line))
        .filter((line) => line.quantity > 0),
    );
  };

  const summary = calculateBagSummary(cart.map((c) => ({ price: c.item.price, quantity: c.quantity })));
  const visibleCategories = activeCatId === "all" ? categories : categories.filter((c) => c.id === activeCatId);

  return (
    <div className="min-h-screen bg-[var(--color-background)] pb-[calc(6rem+env(safe-area-inset-bottom,0px))] lg:pb-12">
      <header className="sd-glass-bar sticky top-0 z-30 border-b border-[var(--color-border)] px-4 md:px-8 h-16 flex items-center justify-between gap-3">
        <Link to="/" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-text)] no-underline hover:text-[var(--color-accent)]">
          <ArrowLeft size={16} />
          <span className="hidden sm:inline">Back to {restaurantName}</span>
          <span className="sm:hidden">Home</span>
        </Link>
        <span className="font-display text-sm font-extrabold text-[var(--color-accent)] truncate">Home Delivery Ordering</span>
        <div className="flex items-center gap-2">
          <Link
            to="/track-order"
            className="hidden sm:inline-flex items-center gap-1.5 rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3 py-1.5 text-xs font-bold text-[var(--color-text-secondary)] hover:text-[var(--color-text)] no-underline"
          >
            <PackageSearch size={13} /> Track Order
          </Link>
          <ThemeToggle />
        </div>
      </header>

      {/* Horizontal mobile/tablet category strip */}
      {categories.length > 0 && (
        <div className="sd-glass-bar sticky top-16 z-20 border-b border-[var(--color-border)]">
          <div className="max-w-[1440px] mx-auto px-4 md:px-8 py-2.5 flex gap-2 overflow-x-auto no-scrollbar">
            <button
              type="button"
              onClick={() => setActiveCatId("all")}
              className={`shrink-0 rounded-full px-4 py-1.5 text-xs font-bold border transition-all ${
                activeCatId === "all" ? "border-transparent text-white shadow-xs" : "border-[var(--color-border)] bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]"
              }`}
              style={activeCatId === "all" ? { background: "var(--gradient-sunset-spice)" } : undefined}
            >
              All Dishes
            </button>
            {categories.map((cat) => (
              <button
                key={cat.id}
                type="button"
                onClick={() => setActiveCatId(cat.id)}
                className={`shrink-0 rounded-full px-4 py-1.5 text-xs font-bold border transition-all ${
                  activeCatId === cat.id ? "border-transparent text-white shadow-xs" : "border-[var(--color-border)] bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]"
                }`}
                style={activeCatId === cat.id ? { background: "var(--gradient-sunset-spice)" } : undefined}
              >
                {cat.name}
              </button>
            ))}
          </div>
        </div>
      )}

      <MotionPage className="max-w-[1440px] mx-auto px-4 md:px-8 py-7 space-y-6">
        {zones.length > 0 && (
          <div className="pub-card px-4 py-3 flex flex-wrap items-center justify-between gap-3">
            <div className="flex items-center gap-2 text-xs font-bold uppercase tracking-wider text-[var(--color-accent)]">
              <MapPin size={14} /> Active Accra Delivery Zones
            </div>
            <div className="flex flex-wrap gap-2">
              {zones.slice(0, 6).map((z) => (
                <span key={z.id} className="inline-flex items-center gap-1.5 rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3 py-1 text-xs font-semibold text-[var(--color-text)]">
                  <span>{z.name}</span>
                  <span className="tabular-nums font-bold text-[var(--color-accent)]">{formatCedis(z.delivery_fee)}</span>
                </span>
              ))}
            </div>
          </div>
        )}

        <div className="grid grid-cols-1 lg:grid-cols-3 gap-8">
          <div className="lg:col-span-2 space-y-9">
            {visibleCategories.map((cat) => (
              <section key={cat.id}>
                <div className="mb-4 flex items-baseline justify-between border-b border-[var(--color-border)] pb-2">
                  <h2 className="font-display text-xl font-extrabold text-[var(--color-text)]">{cat.name}</h2>
                  <span className="text-xs font-semibold text-[var(--color-text-secondary)]">
                    {(cat.available_items ?? []).length} options
                  </span>
                </div>
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                  {(cat.available_items ?? []).map((item) => {
                    const inBag = cart.find((line) => line.item.id === item.id);
                    const imgSrc = resolveDishImage(item.image_url, item.menu_category_id, item.slug);
                    return (
                      <MotionCard key={item.id}>
                        <div className="pub-card pub-card-hover overflow-hidden flex flex-col justify-between h-full">
                          <div>
                            <div className="relative h-40 w-full overflow-hidden bg-[var(--color-surface-secondary)]">
                              <img
                                src={imgSrc}
                                alt={item.name}
                                loading="lazy"
                                onError={(e) => {
                                  (e.currentTarget as HTMLImageElement).src = "/images/hero-jollof.jpg";
                                }}
                                className="h-full w-full object-cover transition-transform duration-500 hover:scale-105"
                              />
                              <span className="tabular-nums absolute bottom-2.5 right-2.5 rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] px-2.5 py-1 text-xs font-extrabold text-[var(--color-accent)] shadow">
                                {formatCedis(item.price)}
                              </span>
                              {item.preparation_time_minutes && (
                                <span className="sd-glass-chip absolute bottom-2.5 left-2.5 inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-semibold text-[var(--color-text)]">
                                  <Clock size={10} /> ~{item.preparation_time_minutes}m
                                </span>
                              )}
                            </div>
                            <div className="p-4 pb-2">
                              <h3 className="font-display font-extrabold text-[var(--color-text)] text-base">{item.name}</h3>
                              <p className="mt-1 text-xs leading-relaxed text-[var(--color-text-secondary)] line-clamp-2">
                                {item.description}
                              </p>
                            </div>
                          </div>
                          <div className="p-4 pt-2">
                            {inBag ? (
                              <div className="flex items-center justify-between rounded-full border border-[var(--color-accent)] bg-[var(--accent-bg)] p-1">
                                <Tooltip label={`Remove one ${item.name}`}>
                                  <button
                                    type="button"
                                    onClick={() => updateQty(item.id, -1)}
                                    aria-label={`Remove one ${item.name}`}
                                    className="grid h-9 w-9 place-items-center rounded-full bg-[var(--color-surface)] text-[var(--color-text)] shadow-xs"
                                  >
                                    <Minus size={14} />
                                  </button>
                                </Tooltip>
                                <span className="tabular-nums font-bold text-sm text-[var(--color-accent)]">
                                  {inBag.quantity} in bag
                                </span>
                                <Tooltip label={`Add one more ${item.name}`}>
                                  <button
                                    type="button"
                                    onClick={() => updateQty(item.id, 1)}
                                    aria-label={`Add one more ${item.name}`}
                                    className="grid h-9 w-9 place-items-center rounded-full bg-[var(--color-accent)] text-white shadow-xs"
                                  >
                                    <Plus size={14} />
                                  </button>
                                </Tooltip>
                              </div>
                            ) : (
                              <motion.button
                                type="button"
                                whileTap={reduce ? undefined : { scale: 0.97 }}
                                transition={SD_SPRING}
                                onClick={() => add(item)}
                                className="btn-accent w-full !min-h-10 !text-xs"
                              >
                                <Plus size={14} /> Add to Bag
                              </motion.button>
                            )}
                          </div>
                        </div>
                      </MotionCard>
                    );
                  })}
                </div>
              </section>
            ))}
          </div>

          {/* Desktop Sticky Order Bag */}
          <aside className="hidden lg:block lg:sticky lg:top-36 h-fit pub-card p-6 shadow-[var(--shadow)]">
            <div className="flex items-center justify-between gap-2 pb-4 border-b border-[var(--color-border)]">
              <h2 className="font-display text-lg font-extrabold flex items-center gap-2">
                <ShoppingBag size={18} className="text-[var(--color-accent)]" /> Your Order Bag
              </h2>
              {summary.itemCount > 0 && (
                <span className="rounded-full bg-[var(--accent-bg)] px-2.5 py-0.5 text-xs font-extrabold text-[var(--color-accent)]">
                  {summary.itemCount} {summary.itemCount === 1 ? "item" : "items"}
                </span>
              )}
            </div>
            {cart.length === 0 ? (
              <p className="mt-5 text-sm text-[var(--color-text-secondary)] leading-relaxed">
                Your bag is empty. Select freshly prepared dishes from the menu to start your delivery order.
              </p>
            ) : (
              <>
                <ul className="mt-3 divide-y divide-[var(--color-border)] max-h-[45vh] overflow-y-auto">
                  {cart.map(({ item, quantity }) => (
                    <li key={item.id} className="py-3 flex items-center justify-between gap-2 text-sm">
                      <div className="min-w-0">
                        <p className="font-bold truncate">{item.name}</p>
                        <p className="tabular-nums text-xs text-[var(--color-text-secondary)]">
                          {formatCedis(item.price * quantity)}
                        </p>
                      </div>
                      <div className="flex items-center gap-1.5 shrink-0">
                        <Tooltip label={`Decrease quantity of ${item.name}`}>
                          <button type="button" onClick={() => updateQty(item.id, -1)} aria-label={`Decrease ${item.name}`} className="h-8 w-8 rounded-lg border border-[var(--color-border)] flex items-center justify-center hover:bg-[var(--color-surface-secondary)]">
                            <Minus size={12} />
                          </button>
                        </Tooltip>
                        <span className="tabular-nums w-5 text-center font-bold">{quantity}</span>
                        <Tooltip label={`Increase quantity of ${item.name}`}>
                          <button type="button" onClick={() => updateQty(item.id, 1)} aria-label={`Increase ${item.name}`} className="h-8 w-8 rounded-lg border border-[var(--color-border)] flex items-center justify-center hover:bg-[var(--color-surface-secondary)]">
                            <Plus size={12} />
                          </button>
                        </Tooltip>
                        <Tooltip label={`Remove ${item.name} from the bag`}>
                          <button type="button" onClick={() => updateQty(item.id, -quantity)} aria-label={`Remove ${item.name}`} className="h-8 w-8 rounded-lg text-[var(--color-danger)] flex items-center justify-center hover:bg-rose-500/10">
                            <Trash2 size={13} />
                          </button>
                        </Tooltip>
                      </div>
                    </li>
                  ))}
                </ul>
                <div className="mt-4 border-t border-[var(--color-border)] pt-4 flex justify-between font-extrabold text-base">
                  <span>Subtotal</span>
                  <span className="tabular-nums text-[var(--color-accent)]">{formatCedis(summary.subtotal)}</span>
                </div>
                <button type="button" onClick={() => navigate("/delivery/checkout")} className="btn-accent w-full mt-4">
                  Proceed to Checkout
                </button>
              </>
            )}
          </aside>
        </div>
      </MotionPage>

      {/* Native Mobile Sticky Bag Bar */}
      <AnimatePresence>
        {summary.itemCount > 0 && (
          <motion.div
            initial={reduce ? false : { y: 24, opacity: 0 }}
            animate={{ y: 0, opacity: 1 }}
            exit={reduce ? undefined : { y: 24, opacity: 0 }}
            transition={SD_SPRING}
            className="fixed bottom-3 left-3 right-3 z-40 lg:hidden"
            style={{ paddingBottom: "env(safe-area-inset-bottom, 0px)" }}
          >
            <div className="flex items-center justify-between gap-3 rounded-2xl border border-white/15 p-2.5 text-white shadow-2xl" style={{ background: "var(--gradient-sunset-spice)" }}>
              <button
                type="button"
                onClick={() => setSheetOpen(true)}
                className="flex flex-1 items-center gap-3 px-2 py-1 text-left"
              >
                <span className="grid h-9 w-9 place-items-center rounded-xl bg-white/20 font-extrabold text-sm tabular-nums">
                  {summary.itemCount}
                </span>
                <div>
                  <p className="text-xs font-bold uppercase tracking-wider opacity-90 flex items-center gap-1">
                    View Bag <ChevronUp size={13} />
                  </p>
                  <p className="font-display tabular-nums text-base font-extrabold">{formatCedis(summary.subtotal)}</p>
                </div>
              </button>
              <button
                type="button"
                onClick={() => navigate("/delivery/checkout")}
                className="rounded-xl bg-[#1B1410] px-4 py-2.5 text-xs font-extrabold text-white shadow-sm shrink-0"
              >
                Checkout →
              </button>
            </div>
          </motion.div>
        )}
      </AnimatePresence>

      {/* Swipeable Mobile Bag Bottom Sheet */}
      <AnimatePresence>
        {sheetOpen && (
          <div className="fixed inset-0 z-50 lg:hidden flex flex-col justify-end" role="dialog" aria-modal="true" aria-label="Order Bag">
            <motion.div
              initial={reduce ? false : { opacity: 0 }}
              animate={{ opacity: 1 }}
              exit={reduce ? undefined : { opacity: 0 }}
              transition={{ duration: reduce ? 0 : 0.18 }}
              className="absolute inset-0 bg-black/55 backdrop-blur-xs"
              onClick={closeSheet}
            />
            <motion.div
              drag={reduce ? false : "y"}
              dragConstraints={{ top: 0, bottom: 320 }}
              dragElastic={{ top: 0.04, bottom: 0.45 }}
              onDragEnd={onSheetDragEnd}
              initial={reduce ? false : { y: "100%" }}
              animate={{ y: 0 }}
              exit={reduce ? undefined : { y: "100%" }}
              transition={reduce ? { duration: 0 } : { duration: 0.25, ease: SD_EASE_OUT }}
              className="relative z-10 flex max-h-[82vh] flex-col rounded-t-3xl border-t border-[var(--color-border)] bg-[var(--color-surface)] shadow-2xl"
              style={{ paddingBottom: "env(safe-area-inset-bottom, 0px)" }}
            >
              <div className="flex justify-center pt-2.5 pb-1 cursor-grab active:cursor-grabbing">
                <span className="h-1.5 w-11 rounded-full bg-[var(--color-border)]" />
              </div>
              <div className="flex items-center justify-between border-b border-[var(--color-border)] px-5 py-3.5">
                <h2 className="font-display text-base font-extrabold flex items-center gap-2">
                  <ShoppingBag size={18} className="text-[var(--color-accent)]" />
                  Order Bag ({summary.itemCount})
                </h2>
                <Tooltip label="Close the order bag">
                  <button type="button" onClick={closeSheet} aria-label="Close bag" className="grid h-9 w-9 place-items-center rounded-full bg-[var(--color-surface-secondary)]">
                    <X size={17} />
                  </button>
                </Tooltip>
              </div>
              <ul className="flex-1 overflow-y-auto divide-y divide-[var(--color-border)] px-5">
                {cart.map(({ item, quantity }) => (
                  <li key={item.id} className="py-3.5 flex items-center justify-between gap-2 text-sm">
                    <div className="min-w-0">
                      <p className="font-bold truncate">{item.name}</p>
                      <p className="tabular-nums text-xs text-[var(--color-text-secondary)]">{formatCedis(item.price * quantity)}</p>
                    </div>
                    <div className="flex items-center gap-1.5 shrink-0">
                      <Tooltip label={`Decrease quantity of ${item.name}`}>
                        <button type="button" onClick={() => updateQty(item.id, -1)} aria-label={`Decrease ${item.name}`} className="h-8 w-8 rounded-lg border border-[var(--color-border)] flex items-center justify-center"><Minus size={12} /></button>
                      </Tooltip>
                      <span className="tabular-nums w-5 text-center font-bold">{quantity}</span>
                      <Tooltip label={`Increase quantity of ${item.name}`}>
                        <button type="button" onClick={() => updateQty(item.id, 1)} aria-label={`Increase ${item.name}`} className="h-8 w-8 rounded-lg border border-[var(--color-border)] flex items-center justify-center"><Plus size={12} /></button>
                      </Tooltip>
                    </div>
                  </li>
                ))}
              </ul>
              <div className="border-t border-[var(--color-border)] p-5 space-y-3">
                <div className="flex justify-between font-extrabold text-base">
                  <span>Subtotal</span>
                  <span className="tabular-nums text-[var(--color-accent)]">{formatCedis(summary.subtotal)}</span>
                </div>
                <button
                  type="button"
                  onClick={() => {
                    closeSheet();
                    navigate("/delivery/checkout");
                  }}
                  className="btn-accent w-full"
                >
                  Proceed to Checkout
                </button>
              </div>
            </motion.div>
          </div>
        )}
      </AnimatePresence>
    </div>
  );
}
