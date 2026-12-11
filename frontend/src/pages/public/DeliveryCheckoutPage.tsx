import { useEffect, useState, type FormEvent } from "react";
import { Link, useNavigate } from "react-router-dom";
import { motion, useReducedMotion } from "framer-motion";
import { ArrowLeft, CheckCircle2, CreditCard, MapPin, ShieldCheck, Truck } from "lucide-react";
import api from "@/lib/api";
import customerApi from "@/lib/customerApi";
import ThemeToggle from "@/components/public/ThemeToggle";
import { MotionPage, SD_SPRING } from "@/components/ui/MotionPrimitives";
import { calculateBagSummary, formatCedis } from "@/lib/hospitality";
import type { ApiResponse, DeliveryZone, MenuItem } from "@/types/api";

interface CartLine { item: MenuItem; quantity: number }

interface SavedAddressSummary {
  id: number;
  label: string;
  contact_name: string;
  contact_phone: string;
  delivery_zone_id: number | null;
  address_line: string;
  city: string;
  area: string | null;
  delivery_instructions: string | null;
  is_default: boolean;
  is_active: boolean;
}

export default function DeliveryCheckoutPage() {
  const navigate = useNavigate();
  const reduce = useReducedMotion();
  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [savedAddresses, setSavedAddresses] = useState<SavedAddressSummary[]>([]);
  const [selectedAddressId, setSelectedAddressId] = useState<string>("");
  const [cart] = useState<CartLine[]>(() => {
    try {
      return JSON.parse(sessionStorage.getItem("sd_delivery_cart") || "[]");
    } catch {
      return [];
    }
  });
  const [zoneId, setZoneId] = useState("");
  const [name, setName] = useState("");
  const [phone, setPhone] = useState("");
  const [email, setEmail] = useState("");
  const [address, setAddress] = useState("");
  const [notes, setNotes] = useState("");
  // Home delivery is settled online for the food order (the backend requires
  // it); the delivery fee can either be added to that payment or paid to the
  // rider in cash.
  const [deliveryFeeMethod, setDeliveryFeeMethod] = useState<"online" | "cash_on_delivery">("online");
  const [onlineEnabled, setOnlineEnabled] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState("");

  const applySavedAddress = (saved: SavedAddressSummary) => {
    setSelectedAddressId(String(saved.id));
    if (saved.contact_name) setName(saved.contact_name);
    if (saved.contact_phone) setPhone(saved.contact_phone);
    if (saved.delivery_zone_id) setZoneId(String(saved.delivery_zone_id));
    const formattedAddress = [saved.address_line, saved.area, saved.city].filter(Boolean).join(", ");
    if (formattedAddress) setAddress(formattedAddress);
    if (saved.delivery_instructions) setNotes(saved.delivery_instructions);
  };

  useEffect(() => {
    api.get<ApiResponse<DeliveryZone[]>>("/delivery-zones").then((res) => {
      const list = res.data?.data ?? [];
      setZones(list);
      setZoneId((prev) => prev || (list[0] ? String(list[0].id) : ""));
    }).catch(() => undefined);
    api
      .get<ApiResponse<{ online_payment_enabled: boolean }>>("/payment-options")
      .then((res) => setOnlineEnabled(Boolean(res.data.data?.online_payment_enabled)))
      .catch(() => undefined);

    // Optional prefill for signed-in customers without triggering 401 errors for guests.
    const customerToken =
      sessionStorage.getItem("special_delicacies_customer_token") ||
      localStorage.getItem("special_delicacies_customer_token");
    if (customerToken) {
      try {
        const rawCustomer =
          sessionStorage.getItem("special_delicacies_customer") ||
          localStorage.getItem("special_delicacies_customer");
        if (rawCustomer) {
          const parsed = JSON.parse(rawCustomer) as { name?: string; phone?: string; email?: string | null };
          if (parsed.name) setName((prev) => prev || parsed.name || "");
          if (parsed.phone) setPhone((prev) => prev || parsed.phone || "");
          if (parsed.email) setEmail((prev) => prev || parsed.email || "");
        }
      } catch {
        // Ignore malformed local customer cache.
      }

      customerApi
        .get<{ data: SavedAddressSummary[] }>("/customer/addresses")
        .then((res) => {
          const active = (res.data?.data ?? []).filter((entry) => entry.is_active !== false);
          setSavedAddresses(active);
          const preferred = active.find((entry) => entry.is_default) ?? active[0];
          if (preferred) {
            applySavedAddress(preferred);
          }
        })
        .catch(() => undefined);
    }
  }, []);

  const selectedZone = zones.find((z) => String(z.id) === zoneId);
  const deliveryFee = Number(selectedZone?.delivery_fee ?? 0);
  const summary = calculateBagSummary(cart.map((c) => ({ price: c.item.price, quantity: c.quantity })), deliveryFee);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (cart.length === 0) {
      setError("Your order bag is empty.");
      return;
    }
    if (!onlineEnabled) {
      setError("Online payment is not configured yet, so home delivery cannot be completed right now.");
      return;
    }
    if (!email.trim()) {
      setError("Enter an email address for your payment receipt.");
      return;
    }
    setSubmitting(true);
    setError("");
    try {
      const res = await api.post<ApiResponse<{ order: { order_number: string }; payment_checkout_url?: string | null }>>(
        "/orders",
        {
          order_type: "delivery",
          delivery_zone_id: Number(zoneId),
          customer_name: name,
          customer_phone: phone,
          customer_email: email.trim(),
          delivery_address: address,
          customer_notes: notes.trim() || undefined,
          payment_method: "gateway",
          delivery_fee_payment_method: deliveryFeeMethod,
          include_delivery_fee: deliveryFeeMethod === "online",
          items: cart.map((l) => ({ menu_item_id: l.item.id, quantity: l.quantity })),
        },
      );
      sessionStorage.removeItem("sd_delivery_cart");
      const order = res.data.data;
      if (order.payment_checkout_url) {
        window.location.assign(order.payment_checkout_url);
        return;
      }
      navigate(`/delivery/confirmation/${encodeURIComponent(order.order.order_number)}`);
    } catch {
      setError("Order could not be placed. Please check your delivery details.");
    } finally {
      setSubmitting(false);
    }
  }

  return (
    <div className="min-h-screen bg-[var(--color-background)]">
      <header className="sd-glass-bar sticky top-0 z-30 border-b border-[var(--color-border)] px-4 md:px-8 h-16 flex items-center justify-between gap-3">
        <Link to="/delivery" className="inline-flex items-center gap-2 text-sm font-bold text-[var(--color-text)] no-underline hover:text-[var(--color-accent)]">
          <ArrowLeft size={16} /> Edit Bag
        </Link>
        <span className="font-display text-sm font-extrabold text-[var(--color-accent)] truncate">Delivery Checkout</span>
        <ThemeToggle />
      </header>

      <MotionPage className="max-w-5xl mx-auto px-4 py-8 md:py-10 grid grid-cols-1 md:grid-cols-3 gap-7">
        <form onSubmit={submit} className="md:col-span-2 pub-card p-6 md:p-7 space-y-5">
          <div className="flex items-center gap-3 border-b border-[var(--color-border)] pb-4">
            <span className="grid h-10 w-10 place-items-center rounded-xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
              <Truck size={19} />
            </span>
            <div>
              <h1 className="font-display text-xl font-extrabold">Delivery Details</h1>
              <p className="text-xs text-[var(--color-text-secondary)]">Dispatched fresh from our Accra kitchen</p>
            </div>
          </div>

          {savedAddresses.length > 0 && (
            <div className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3.5 space-y-2">
              <p className="text-[11px] font-bold uppercase tracking-wider text-[var(--color-accent)] flex items-center gap-1.5">
                <MapPin size={12} /> Saved Addresses
              </p>
              <div className="flex flex-wrap gap-2">
                {savedAddresses.map((saved) => {
                  const active = selectedAddressId === String(saved.id);
                  return (
                    <button
                      key={saved.id}
                      type="button"
                      onClick={() => applySavedAddress(saved)}
                      className={`rounded-full px-3 py-1.5 text-xs font-bold border transition-all ${
                        active
                          ? "border-transparent text-white shadow-xs"
                          : "border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text)]"
                      }`}
                      style={active ? { background: "var(--gradient-sunset-spice)" } : undefined}
                    >
                      {saved.label}{saved.area ? ` · ${saved.area}` : ""}
                    </button>
                  );
                })}
              </div>
            </div>
          )}

          {error && (
            <p role="alert" className="rounded-xl border border-rose-500/30 bg-rose-500/10 p-3.5 text-sm text-rose-700 dark:text-rose-300">
              {error}
            </p>
          )}

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Full Name *
              <input required value={name} onChange={(e) => setName(e.target.value)} className="pub-input mt-1.5" placeholder="Ama Mensah" />
            </label>
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Phone *
              <input required value={phone} onChange={(e) => setPhone(e.target.value)} className="pub-input mt-1.5" placeholder="+233 24 400 0001" />
            </label>
          </div>

          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Email *
            <input required type="email" value={email} onChange={(e) => setEmail(e.target.value)} className="pub-input mt-1.5" placeholder="ama@example.com" />
          </label>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              <span className="inline-flex items-center gap-1"><MapPin size={12} /> Delivery Zone *</span>
              <select value={zoneId} onChange={(e) => setZoneId(e.target.value)} className="pub-input mt-1.5">
                {zones.map((z) => (
                  <option key={z.id} value={z.id}>
                    {z.name} — {formatCedis(z.delivery_fee)}
                  </option>
                ))}
              </select>
            </label>

            <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">
              <span className="inline-flex items-center gap-1"><CreditCard size={12} /> Delivery Fee</span>
              <select value={deliveryFeeMethod} onChange={(e) => setDeliveryFeeMethod(e.target.value as "online" | "cash_on_delivery")} className="pub-input mt-1.5">
                <option value="online">Add to online payment</option>
                <option value="cash_on_delivery">Pay rider in cash</option>
              </select>
            </label>
          </div>

          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Street Address & Landmark *
            <input required value={address} onChange={(e) => setAddress(e.target.value)} className="pub-input mt-1.5" placeholder="14 Lokko Street, Osu, black gate" />
          </label>

          <label className="block text-xs font-bold uppercase tracking-wider text-[var(--color-text-secondary)]">Driver / Kitchen Notes
            <textarea rows={2} value={notes} onChange={(e) => setNotes(e.target.value)} className="pub-input mt-1.5" placeholder="Extra pepper sauce, call at gate..." />
          </label>

          <motion.button
            type="submit"
            disabled={submitting || cart.length === 0}
            whileHover={reduce || submitting || cart.length === 0 ? undefined : { y: -1 }}
            whileTap={reduce || submitting || cart.length === 0 ? undefined : { scale: 0.98 }}
            transition={SD_SPRING}
            className="btn-accent w-full"
          >
            <CheckCircle2 size={17} /> {submitting ? "Placing Order..." : `Place Order · ${formatCedis(summary.total)}`}
          </motion.button>
        </form>

        <aside className="pub-card md:sticky md:top-24 p-6 h-fit space-y-4">
          <div className="flex items-center justify-between gap-2">
            <h2 className="font-display text-lg font-extrabold">Order Summary</h2>
            <span className="inline-flex items-center gap-1 text-[11px] font-bold text-emerald-600 dark:text-emerald-400">
              <ShieldCheck size={13} /> Secured
            </span>
          </div>
          <ul className="divide-y divide-[var(--color-border)] text-sm">
            {cart.map((l) => (
              <li key={l.item.id} className="py-2.5 flex justify-between gap-2">
                <span className="font-medium">{l.quantity}× {l.item.name}</span>
                <span className="tabular-nums font-semibold shrink-0">{formatCedis(l.item.price * l.quantity)}</span>
              </li>
            ))}
          </ul>
          <div className="border-t border-[var(--color-border)] pt-3.5 text-sm space-y-2">
            <div className="flex justify-between text-[var(--color-text-secondary)]">
              <span>Subtotal</span>
              <span className="tabular-nums font-semibold text-[var(--color-text)]">{formatCedis(summary.subtotal)}</span>
            </div>
            <div className="flex justify-between text-[var(--color-text-secondary)]">
              <span>Delivery Fee</span>
              <span className="tabular-nums font-semibold text-[var(--color-text)]">{formatCedis(summary.deliveryFee)}</span>
            </div>
            <div className="flex justify-between font-extrabold text-base pt-2.5 border-t border-[var(--color-border)]">
              <span>Total</span>
              <span className="tabular-nums text-[var(--color-accent)]">{formatCedis(summary.total)}</span>
            </div>
          </div>
        </aside>
      </MotionPage>
    </div>
  );
}
