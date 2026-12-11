import { useEffect, useRef } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import { ArrowRight, Minus, Plus, ShoppingBag, Trash2, UtensilsCrossed, X } from "lucide-react";
import { motion, useReducedMotion } from "framer-motion";
import { calculateBagSummary, formatCedis, resolveDishImage } from "@/lib/hospitality";
import { useOrderBag } from "@/lib/orderBag";
import { SD_EASE_OUT, useSwipeDismiss } from "@/components/ui/MotionPrimitives";

interface OrderBagDrawerProps {
  open: boolean;
  onClose: () => void;
}

/**
 * Right-hand order bag pane. It edits the same session bag the delivery
 * checkout already reads, then hands the customer to the existing delivery
 * checkout or the table QR ordering flow.
 */
export default function OrderBagDrawer({ open, onClose }: OrderBagDrawerProps) {
  const navigate = useNavigate();
  const { pathname } = useLocation();
  const { lines, updateQuantity, removeLine } = useOrderBag();
  const closeButtonRef = useRef<HTMLButtonElement | null>(null);
  const restoreFocusRef = useRef<HTMLElement | null>(null);
  const previousPathRef = useRef(pathname);
  const reduce = useReducedMotion();
  const onDragEnd = useSwipeDismiss("x", onClose);

  const summary = calculateBagSummary(lines.map((line) => ({ price: line.item.price, quantity: line.quantity })));

  useEffect(() => {
    if (previousPathRef.current === pathname) return;
    previousPathRef.current = pathname;
    if (open) onClose();
  }, [pathname, open, onClose]);

  useEffect(() => {
    if (!open) return;

    restoreFocusRef.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    closeButtonRef.current?.focus();

    const onKeyDown = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        onClose();
      }
    };
    document.addEventListener("keydown", onKeyDown);

    return () => {
      document.removeEventListener("keydown", onKeyDown);
      document.body.style.overflow = previousOverflow;
      restoreFocusRef.current?.focus?.();
    };
  }, [open, onClose]);

  if (!open) return null;

  const go = (path: string) => {
    onClose();
    navigate(path);
  };

  return (
    <div className="fixed inset-0 z-[70] flex justify-end" role="presentation">
      <div className="sd-fade-in absolute inset-0 bg-black/55 backdrop-blur-xs" onClick={onClose} aria-hidden="true" />

      <motion.aside
        role="dialog"
        aria-modal="true"
        aria-label="Your order bag"
        initial={reduce ? false : { x: "100%" }}
        animate={{ x: 0 }}
        transition={reduce ? { duration: 0 } : { duration: 0.24, ease: SD_EASE_OUT }}
        drag={reduce ? false : "x"}
        dragConstraints={{ left: 0, right: 0 }}
        dragElastic={{ left: 0, right: 0.25 }}
        onDragEnd={onDragEnd}
        className="relative flex h-full w-[min(23.5rem,92vw)] flex-col border-l shadow-2xl"
        style={{
          background: "var(--color-surface)",
          borderColor: "var(--color-border)",
          paddingBottom: "env(safe-area-inset-bottom, 0px)",
        }}
      >
        <div className="flex items-start justify-between gap-3 border-b px-5 py-4" style={{ borderColor: "var(--color-border)" }}>
          <div className="min-w-0">
            <span className="text-[10px] font-bold uppercase tracking-[0.18em]" style={{ color: "var(--color-accent)" }}>
              Signed in · Ready to order
            </span>
            <p className="flex items-center gap-2 font-display text-lg font-extrabold text-[var(--color-text)]">
              <ShoppingBag size={18} className="text-[var(--color-accent)]" aria-hidden="true" />
              Your Order Bag
            </p>
          </div>
          <button
            ref={closeButtonRef}
            type="button"
            onClick={onClose}
            aria-label="Close order bag"
            className="grid h-10 w-10 shrink-0 place-items-center rounded-full transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2"
            style={{
              color: "var(--color-text-secondary)",
              background: "var(--color-surface-secondary)",
              outlineColor: "var(--color-accent)",
            }}
          >
            <X size={18} />
          </button>
        </div>

        {lines.length === 0 ? (
          <div className="flex flex-1 flex-col items-center justify-center gap-4 px-8 text-center">
            <span
              className="grid h-16 w-16 place-items-center rounded-2xl text-white shadow-sm"
              style={{ background: "var(--gradient-sunset-spice)" }}
            >
              <UtensilsCrossed size={26} aria-hidden="true" />
            </span>
            <div>
              <p className="font-display text-base font-extrabold text-[var(--color-text)]">Your bag is empty</p>
              <p className="mt-1 text-sm leading-relaxed text-[var(--color-text-secondary)]">
                Add freshly prepared dishes, then check out for delivery or send your order to a table.
              </p>
            </div>
            <button type="button" onClick={() => go("/delivery")} className="btn-accent w-full">
              <UtensilsCrossed size={15} />
              Browse Dishes
            </button>
          </div>
        ) : (
          <>
            <ul className="flex-1 divide-y overflow-y-auto overscroll-contain px-5" style={{ borderColor: "var(--color-border)" }}>
              {lines.map(({ item, quantity }) => (
                <li key={item.id} className="flex items-center gap-3 py-3.5">
                  <img
                    src={resolveDishImage(item.image_url, item.menu_category_id, item.slug)}
                    alt={item.name}
                    loading="lazy"
                    className="h-14 w-14 shrink-0 rounded-xl border object-cover"
                    style={{ borderColor: "var(--color-border)", background: "var(--color-surface-secondary)" }}
                  />
                  <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-bold text-[var(--color-text)]">{item.name}</p>
                    <p className="tabular-nums text-xs font-semibold text-[var(--color-text-secondary)]">
                      {formatCedis(item.price)} each
                    </p>
                    <div className="mt-2 flex items-center gap-1.5">
                      <button
                        type="button"
                        onClick={() => updateQuantity(item.id, -1)}
                        aria-label={`Remove one ${item.name}`}
                        className="grid h-8 w-8 place-items-center rounded-full border transition-colors hover:border-[var(--color-accent)]"
                        style={{ borderColor: "var(--color-border)", color: "var(--color-text)" }}
                      >
                        <Minus size={12} />
                      </button>
                      <span className="tabular-nums w-6 text-center text-sm font-extrabold text-[var(--color-text)]">
                        {quantity}
                      </span>
                      <button
                        type="button"
                        onClick={() => updateQuantity(item.id, 1)}
                        aria-label={`Add one more ${item.name}`}
                        className="grid h-8 w-8 place-items-center rounded-full text-white"
                        style={{ background: "var(--gradient-sunset-spice)" }}
                      >
                        <Plus size={12} />
                      </button>
                      <button
                        type="button"
                        onClick={() => removeLine(item.id)}
                        aria-label={`Remove ${item.name} from bag`}
                        className="ml-auto grid h-8 w-8 place-items-center rounded-full text-[var(--color-danger)] transition-colors hover:bg-rose-500/10"
                      >
                        <Trash2 size={13} />
                      </button>
                    </div>
                  </div>
                  <span className="tabular-nums shrink-0 self-start text-sm font-extrabold text-[var(--color-accent)]">
                    {formatCedis(item.price * quantity)}
                  </span>
                </li>
              ))}
            </ul>

            <div className="border-t px-5 py-4" style={{ borderColor: "var(--color-border)" }}>
              <button
                type="button"
                onClick={() => go("/delivery")}
                className="mb-4 inline-flex items-center gap-1.5 text-xs font-extrabold text-[var(--color-accent)] hover:underline"
              >
                <Plus size={13} />
                Add more dishes
              </button>

              <div className="flex items-baseline justify-between text-sm text-[var(--color-text-secondary)]">
                <span>
                  Subtotal · {summary.itemCount} {summary.itemCount === 1 ? "item" : "items"}
                </span>
                <span className="tabular-nums font-extrabold text-[var(--color-text)]">{formatCedis(summary.subtotal)}</span>
              </div>

              <div className="mt-3 grid gap-2">
                <button type="button" onClick={() => go("/delivery/checkout")} className="btn-accent w-full justify-between">
                  <span className="inline-flex items-center gap-2">
                    <ShoppingBag size={15} />
                    Checkout Delivery
                  </span>
                  <ArrowRight size={15} />
                </button>
                <button
                  type="button"
                  onClick={() => go("/table")}
                  className="inline-flex min-h-11 w-full items-center justify-center gap-2 rounded-full border text-sm font-bold transition-colors hover:border-[var(--color-accent)]"
                  style={{ borderColor: "var(--color-border)", color: "var(--color-text)" }}
                >
                  <UtensilsCrossed size={15} className="text-[var(--color-accent)]" />
                  Order for a Table
                </button>
              </div>
              <p className="mt-2.5 text-center text-[11px] leading-relaxed text-[var(--color-text-secondary)]">
                For table service, scan the QR code on your table to open its menu.
              </p>
            </div>
          </>
        )}
      </motion.aside>
    </div>
  );
}
