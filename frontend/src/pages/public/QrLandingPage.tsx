import { useEffect, useState } from "react";
import { Link, useNavigate, useParams, useSearchParams } from "react-router-dom";
import { AnimatePresence, motion, useReducedMotion } from "framer-motion";
import { AlertTriangle, CreditCard, Minus, Plus, Utensils } from "lucide-react";
import api from "@/lib/api";
import ThemeToggle from "@/components/public/ThemeToggle";
import { MotionCard, MotionPage, SD_SPRING } from "@/components/ui/MotionPrimitives";
import { useRestaurantName } from "@/hooks/useRestaurantName";
import Tooltip from "@/components/ui/Tooltip";
import { calculateBagSummary, formatCedis, resolveDishImage } from "@/lib/hospitality";
import type { ApiResponse, MenuCategory, MenuItem } from "@/types/api";

interface TableDetails {
  table_number: string;
  seating_area_name?: string | null;
}

export default function QrLandingPage() {
  const { token: routeToken } = useParams();
  const [searchParams] = useSearchParams();
  const restaurantName = useRestaurantName();
  const reduce = useReducedMotion();
  // QR printouts point at /table/?token=<64-char token>; the path form is kept
  // for older links.
  const qrToken = routeToken || searchParams.get("token") || "";

  const navigate = useNavigate();
  const [table, setTable] = useState<TableDetails | null>(null);
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [bag, setBag] = useState<Array<{ item: MenuItem; qty: number }>>([]);
  const [placing, setPlacing] = useState(false);
  const [error, setError] = useState("");
  const [onlineEnabled, setOnlineEnabled] = useState(false);
  const [paymentMethod, setPaymentMethod] = useState<"cash" | "gateway">("cash");
  const [email, setEmail] = useState("");

  useEffect(() => {
    if (!qrToken) {
      setError("No QR code token was provided. Please scan the code on your table again.");
      return;
    }
    api
      .get<ApiResponse<TableDetails>>(`/table-lookup/${encodeURIComponent(qrToken)}`)
      .then((res) => setTable(res.data.data))
      .catch(() => setError("This table QR code is invalid or has been revoked. Please ask a member of staff for help."));
    api
      .get<ApiResponse<MenuCategory[]>>("/menu")
      .then((res) => setCategories(res.data.data ?? []))
      .catch(() => undefined);
    api
      .get<ApiResponse<{ online_payment_enabled: boolean }>>("/payment-options")
      .then((res) => setOnlineEnabled(Boolean(res.data.data?.online_payment_enabled)))
      .catch(() => undefined);
  }, [qrToken]);

  const adjust = (item: MenuItem, delta: number) => {
    setBag((prev) => {
      const found = prev.find((l) => l.item.id === item.id);
      if (!found && delta > 0) return [...prev, { item, qty: 1 }];
      return prev
        .map((l) => (l.item.id === item.id ? { ...l, qty: l.qty + delta } : l))
        .filter((l) => l.qty > 0);
    });
  };

  async function placeDineInOrder() {
    if (bag.length === 0 || !qrToken) return;
    if (paymentMethod === "gateway" && !email.trim()) {
      setError("Enter an email address so the payment receipt can be sent to you.");
      return;
    }
    setPlacing(true);
    setError("");
    try {
      const res = await api.post<ApiResponse<{ order: { order_number: string }; payment_checkout_url?: string | null }>>(
        "/orders",
        {
          order_type: "dine_in",
          qr_token: qrToken,
          payment_method: paymentMethod,
          customer_email: paymentMethod === "gateway" ? email.trim() : undefined,
          items: bag.map((l) => ({ menu_item_id: l.item.id, quantity: l.qty })),
        },
      );
      const order = res.data.data;
      if (order.payment_checkout_url) {
        window.location.assign(order.payment_checkout_url);
        return;
      }
      navigate(`/track-order?order=${encodeURIComponent(order.order.order_number)}`);
    } catch {
      setError("We could not send your order to the kitchen. Please check the menu and try again.");
    } finally {
      setPlacing(false);
    }
  }

  const summary = calculateBagSummary(bag.map((b) => ({ price: b.item.price, quantity: b.qty })));

  return (
    <div className="min-h-screen bg-[var(--color-background)] pb-[calc(6rem+env(safe-area-inset-bottom,0px))]">
      <header className="sd-glass-bar sticky top-0 z-30 border-b border-[var(--color-border)] px-4 py-3 flex items-center justify-between gap-3">
        <div className="flex items-center gap-3">
          <span
            className="grid h-10 w-10 place-items-center rounded-xl text-white shadow-sm"
            style={{ background: "var(--gradient-sunset-spice)" }}
          >
            <Utensils size={18} />
          </span>
          <div>
            <p className="font-display font-extrabold text-sm">Table {table?.table_number ?? "—"}</p>
            <p className="text-xs text-[var(--color-text-secondary)]">{table?.seating_area_name ?? restaurantName}</p>
          </div>
        </div>
        <div className="flex items-center gap-2">
          <Link to="/menu" className="rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3 py-1.5 text-xs font-bold text-[var(--color-accent)] no-underline">
            Full Menu
          </Link>
          <ThemeToggle />
        </div>
      </header>

      <MotionPage className="max-w-3xl mx-auto px-4 py-6 space-y-7">
        {error && (
          <div className="flex items-start gap-2.5 rounded-2xl border border-[var(--color-danger)]/40 bg-[var(--color-danger)]/10 p-3.5 text-sm font-semibold text-[var(--color-danger)]">
            <AlertTriangle size={16} className="mt-0.5 shrink-0" />
            <span>{error}</span>
          </div>
        )}

        {categories.map((cat) => (
          <section key={cat.id} className="space-y-3">
            <h2 className="font-display text-lg font-extrabold border-b border-[var(--color-border)] pb-2">{cat.name}</h2>
            {(cat.available_items ?? []).map((item) => {
              const found = bag.find((l) => l.item.id === item.id);
              return (
                <MotionCard key={item.id}>
                  <div className="pub-card pub-card-hover p-3.5 flex items-center justify-between gap-3.5">
                    <img
                      src={resolveDishImage(item.image_url, item.menu_category_id, item.slug)}
                      alt={item.name}
                      className="h-16 w-16 shrink-0 rounded-xl object-cover bg-[var(--color-surface-secondary)]"
                    />
                    <div className="min-w-0 flex-1">
                      <p className="font-display font-bold text-sm leading-snug">{item.name}</p>
                      <p className="tabular-nums mt-0.5 text-xs font-extrabold text-[var(--color-accent)]">{formatCedis(item.price)}</p>
                    </div>
                    {found ? (
                      <div className="flex items-center gap-1.5 shrink-0">
                        <Tooltip label={`Remove one ${item.name}`}>
                          <button type="button" onClick={() => adjust(item, -1)} aria-label={`Remove one ${item.name}`} className="grid h-8 w-8 place-items-center rounded-full border border-[var(--color-border)]"><Minus size={13} /></button>
                        </Tooltip>
                        <span className="tabular-nums w-5 text-center text-sm font-extrabold">{found.qty}</span>
                        <Tooltip label={`Add one ${item.name}`}>
                          <button type="button" onClick={() => adjust(item, 1)} aria-label={`Add one ${item.name}`} className="grid h-8 w-8 place-items-center rounded-full bg-[var(--color-accent)] text-white"><Plus size={13} /></button>
                        </Tooltip>
                      </div>
                    ) : (
                      <button type="button" onClick={() => adjust(item, 1)} className="btn-accent !min-h-9 !px-3.5 !py-1.5 !text-xs shrink-0">
                        <Plus size={13} /> Add
                      </button>
                    )}
                  </div>
                </MotionCard>
              );
            })}
          </section>
        ))}

        {bag.length > 0 && onlineEnabled && (
          <section className="pub-card p-4 space-y-3">
            <p className="font-display text-sm font-extrabold flex items-center gap-2"><CreditCard size={15} /> How would you like to pay?</p>
            <label className="flex items-center gap-2 text-sm font-semibold">
              <input type="radio" name="qr-payment" checked={paymentMethod === "cash"} onChange={() => setPaymentMethod("cash")} />
              Pay at the table
            </label>
            <label className="flex items-center gap-2 text-sm font-semibold">
              <input type="radio" name="qr-payment" checked={paymentMethod === "gateway"} onChange={() => setPaymentMethod("gateway")} />
              Pay online now
            </label>
            {paymentMethod === "gateway" && (
              <input
                type="email"
                required
                value={email}
                onChange={(e) => setEmail(e.target.value)}
                placeholder="Email for your payment receipt"
                className="pub-input"
              />
            )}
          </section>
        )}
      </MotionPage>

      <AnimatePresence>
        {summary.itemCount > 0 && (
          <motion.div
            initial={reduce ? false : { y: 20, opacity: 0 }}
            animate={{ y: 0, opacity: 1 }}
            exit={reduce ? undefined : { y: 20, opacity: 0 }}
            transition={SD_SPRING}
            className="fixed bottom-4 left-4 right-4 max-w-md mx-auto z-40"
            style={{ paddingBottom: "env(safe-area-inset-bottom, 0px)" }}
          >
            <button type="button" onClick={placeDineInOrder} disabled={placing || !qrToken} className="btn-accent w-full shadow-2xl justify-between px-5">
              <span>{placing ? "Sending to kitchen..." : `Send Table Order (${summary.itemCount})`}</span>
              <span className="tabular-nums font-extrabold">{formatCedis(summary.subtotal)}</span>
            </button>
          </motion.div>
        )}
      </AnimatePresence>
    </div>
  );
}
