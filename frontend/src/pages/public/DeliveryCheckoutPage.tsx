import { useEffect, useState, useMemo } from "react";
import { useNavigate, Link } from "react-router-dom";
import { useForm } from "react-hook-form";
import { zodResolver } from "@hookform/resolvers/zod";
import { z } from "zod";
import {
  ArrowLeft,
  Banknote,
  ShoppingCart,
  MapPin,
  Phone,
  User,
  FileText,
  ChevronDown,
  AlertCircle,
  Loader2,
  CreditCard,
  Building2,
} from "lucide-react";
import api, { cachedGet } from "@/lib/api";
import customerApi from "@/lib/customerApi";
import type { ApiResponse, DeliveryZone, PlacedOrder } from "@/types/api";
import type { CartEntry } from "./DeliveryPage";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import ThemeToggle from "@/components/public/ThemeToggle";
import PageHeader from "@/components/public/PageHeader";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import { assetUrl } from "@/lib/assetUrl";

// ─── Helpers ─────────────────────────────────────────────────────────────────

function formatCurrency(val: number): string {
  return `GH₵ ${val.toFixed(2)}`;
}

function parseCurrency(str: string): number {
  const val = parseFloat(str);
  return isNaN(val) ? 0 : val;
}

function getCartFromSession(): CartEntry[] {
  try {
    const raw = sessionStorage.getItem("delivery_cart");
    if (!raw) return [];
    const parsed = JSON.parse(raw);
    return Array.isArray(parsed) ? parsed : [];
  } catch {
    return [];
  }
}

// ─── Validation schema ───────────────────────────────────────────────────────

const checkoutSchema = z.object({
  customer_name: z.string().min(2, "Name must be at least 2 characters"),
  customer_phone: z
    .string()
    .regex(
      /^(\+233|0)[0-9]{9}$/,
      "Enter a valid Ghana phone number (e.g. 024 XXX XXXX or +233 24 XXX XXXX)"
    ),
  delivery_zone_id: z.string().optional(),
  delivery_address: z.string().optional(),
  customer_notes: z.string().max(500, "Notes must not exceed 500 characters").optional(),
});

type CheckoutFormValues = z.infer<typeof checkoutSchema>;

// ─── Field wrapper ────────────────────────────────────────────────────────────

function FieldError({ message }: { message?: string }) {
  if (!message) return null;
  return (
    <p className="sd-error mt-1.5 flex items-center gap-1">
      <AlertCircle size={12} aria-hidden="true" />
      {message}
    </p>
  );
}

function FieldLabel({
  htmlFor,
  children,
  required,
}: {
  htmlFor: string;
  children: React.ReactNode;
  required?: boolean;
}) {
  return (
    <label
      htmlFor={htmlFor}
      className="sd-field-label mb-1.5 block"
    >
      {children}
      {required && <span className="ml-1 text-[var(--color-danger)]">*</span>}
    </label>
  );
}

const inputClass = "sd-input";
const inputNormal = "";
const inputError = "sd-input--error";

// ─── Main Page ────────────────────────────────────────────────────────────────

export default function DeliveryCheckoutPage() {
  const navigate = useNavigate();
  const { content } = useRestaurantContent();

  const [cartItems, setCartItems] = useState<CartEntry[]>([]);
  const [zones, setZones] = useState<DeliveryZone[]>([]);
  const [zonesLoading, setZonesLoading] = useState(false);
  const [apiError, setApiError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [fulfillment, setFulfillment] = useState<"pickup" | "delivery">("pickup");
  const [deliveryFeeMethod, setDeliveryFeeMethod] = useState<"online" | "cash_on_delivery">("online");
  const [gatewayEnabled, setGatewayEnabled] = useState(false);
  const [gatewayName, setGatewayName] = useState("Paystack");
  const [paymentMethod, setPaymentMethod] = useState<"cash" | "gateway">("cash");
  const [customerEmail, setCustomerEmail] = useState("");
  // DEC-03: organisations the signed-in customer may order for. Empty for guests.
  const [organisations, setOrganisations] = useState<{ id: number; name: string; role: string }[]>([]);
  const [organisationId, setOrganisationId] = useState("");

  const {
    register,
    handleSubmit,
    watch,
    formState: { errors },
  } = useForm<CheckoutFormValues>({
    resolver: zodResolver(checkoutSchema),
    defaultValues: {
      customer_name: "",
      customer_phone: "",
      delivery_zone_id: "",
      delivery_address: "",
      customer_notes: "",
    },
  });

  const selectedZoneId = watch("delivery_zone_id");

  // Load cart + zones from session on mount
  useEffect(() => {
    document.title = "Checkout | Special Delicacies";

    const cart = getCartFromSession();
    if (cart.length === 0) {
      navigate("/delivery", { replace: true });
      return;
    }
    setCartItems(cart);

    let cancelled = false;
    setZonesLoading(true);
    cachedGet<ApiResponse<{ online_payment_enabled: boolean; gateway_name: string | null }>>("/payment-options")
      .then((res) => {
        if (!cancelled && res.data.success) {
          setGatewayEnabled(res.data.data.online_payment_enabled);
          setGatewayName(res.data.data.gateway_name || "Online payment");
        }
      }).catch(() => undefined);
    api
      .get<ApiResponse<DeliveryZone[]>>("/delivery-zones")
      .then((res) => {
        if (!res.data?.success || !Array.isArray(res.data.data)) {
          throw new Error("Delivery zones could not be loaded.");
        }
        const active = res.data.data.filter((zone) => zone.is_active !== false);
        if (!cancelled) {
          setZones(active);
          sessionStorage.setItem("delivery_zones", JSON.stringify(active));
          setApiError(active.length === 0 ? "No delivery zones are currently available." : null);
        }
      })
      .catch(() => {
        if (!cancelled) setApiError("Could not load delivery zones. Please refresh and try again.");
      })
      .finally(() => {
        if (!cancelled) setZonesLoading(false);
      });
    return () => { cancelled = true; };
  }, [navigate]);

  // Organisation ordering is optional: only signed-in customers who hold an
  // order-placing role in an organisation see the selector. Guests continue
  // with an ordinary personal order.
  useEffect(() => {
    if (!sessionStorage.getItem("special_delicacies_customer_token")) return;
    let cancelled = false;
    customerApi
      .get<{ data: { id: number; name: string; role: string }[] }>("/customer/organisations")
      .then((response) => {
        if (cancelled) return;
        setOrganisations(response.data.data.filter((organisation) => organisation.role === "owner" || organisation.role === "administrator"));
      })
      .catch(() => { /* Personal checkout still works without organisation data. */ });
    return () => { cancelled = true; };
  }, []);

  // Computed order totals
  const subtotal = useMemo(
    () => cartItems.reduce((sum, e) => sum + parseCurrency(e.item.price) * e.quantity, 0),
    [cartItems]
  );

  const selectedZone = useMemo(
    () => zones.find((z) => z.id === parseInt(selectedZoneId || "0", 10)) ?? null,
    [zones, selectedZoneId]
  );

  const deliveryFee = selectedZone ? parseCurrency(selectedZone.delivery_fee) : 0;
  const onlineAmount = subtotal + (fulfillment === "delivery" && deliveryFeeMethod === "online" ? deliveryFee : 0);

  // Submit
  const onSubmit = async (values: CheckoutFormValues) => {
    setApiError(null);
    if (fulfillment === "delivery" && !values.delivery_zone_id) {
      setApiError("Select a delivery area before continuing.");
      return;
    }
    if (fulfillment === "delivery" && (values.delivery_address?.trim().length ?? 0) < 10) {
      setApiError("Enter a complete delivery address, including a nearby landmark or locality.");
      return;
    }
    if (fulfillment === "delivery" && !gatewayEnabled) {
      setApiError("Online payment is required for home delivery and is currently unavailable.");
      return;
    }
    if (fulfillment === "delivery") setPaymentMethod("gateway");
    if (paymentMethod === "gateway" && !customerEmail.trim()) {
      setApiError("Enter your email address to continue to secure online payment.");
      return;
    }
    setSubmitting(true);

    const payload = {
      order_type: fulfillment,
      payment_method: fulfillment === "delivery" ? "gateway" : paymentMethod,
      customer_email: (fulfillment === "delivery" || paymentMethod === "gateway") ? customerEmail.trim() : undefined,
      customer_name: values.customer_name.trim(),
      customer_phone: values.customer_phone.trim(),
      ...(fulfillment === "delivery" ? {
        delivery_zone_id: parseInt(values.delivery_zone_id || "0", 10),
        delivery_fee_payment_method: deliveryFeeMethod,
        include_delivery_fee: deliveryFeeMethod === "online",
        delivery_address: values.delivery_address?.trim(),
      } : {}),
      customer_notes: values.customer_notes?.trim() || undefined,
      ...(organisationId ? { organisation_id: Number(organisationId) } : {}),
      items: cartItems.map((e) => ({
        menu_item_id: e.menu_item_id,
        quantity: e.quantity,
        special_instructions: e.special_instructions || undefined,
      })),
    };

    try {
      const res = await api.post<ApiResponse<PlacedOrder>>("/orders", payload);
      if (res.data?.success && res.data.data) {
        const order = res.data.data;
        if (order.payment_checkout_url) {
          window.location.assign(order.payment_checkout_url);
          return;
        }
        sessionStorage.removeItem("delivery_cart");
        navigate(`/delivery/confirmation/${order.order_number}`, {
          state: { order },
          replace: true,
        });
      } else {
        setApiError(res.data?.message ?? "Failed to place order. Please try again.");
      }
    } catch (err: unknown) {
      const axiosErr = err as {
        response?: { data?: { message?: string; errors?: Record<string, string[]> } };
      };
      const serverMessage = axiosErr.response?.data?.message;
      const serverErrors = axiosErr.response?.data?.errors;
      if (serverErrors) {
        const first = Object.values(serverErrors)[0]?.[0];
        setApiError(first ?? serverMessage ?? "Failed to place order. Please try again.");
      } else {
        setApiError(serverMessage ?? "Failed to place order. Please check your connection and try again.");
      }
    } finally {
      setSubmitting(false);
    }
  };

  if (cartItems.length === 0) {
    return <LoadingSpinner message="Redirecting…" />;
  }

  return (
    <div className="flex min-h-screen flex-col bg-[var(--color-background)]">
      {/* Header */}
      <header className="sd-glass sticky top-0 z-30 border-b border-[var(--color-border)]">
        <div className="sd-container flex h-16 items-center justify-between gap-4">
          <Link to="/delivery" className="sd-btn sd-btn--ghost sd-btn--sm">
            <ArrowLeft size={16} aria-hidden="true" />
            Back to menu
          </Link>
          <div className="flex items-center gap-2">
            {content.restaurant_logo && <img src={assetUrl(content.restaurant_logo) ?? undefined} alt={content.restaurant_name} className="h-8 w-8 rounded-lg object-contain" />}
            <ShoppingCart size={16} className="text-[var(--color-accent)]" />
            <span className="hidden text-sm font-semibold text-[var(--color-text)] sm:block">
              {content.restaurant_name}
            </span>
          </div>
          <ThemeToggle />
        </div>
      </header>

      <PageHeader
        eyebrow="Checkout"
        title="Complete your order"
        subtitle="Choose collection or home delivery, then add your contact details."
      />

      <section className="sd-section-tight flex-1">
        <div className="sd-container">

        <form onSubmit={handleSubmit(onSubmit)}>
          <div className="flex flex-col lg:flex-row gap-8">
            {/* ── LEFT: Form ───────────────────────────────────────────────── */}
            <div className="flex-1 space-y-5">
              <section className="sd-panel">
                <h2 className="mb-3 text-sm font-semibold uppercase tracking-wide text-[var(--color-text)]">How would you like your order?</h2>
                <div className="grid gap-3 sm:grid-cols-2">
                  {([['pickup', 'Pick Up My Order', 'Collect at the restaurant. No delivery address or fee.'], ['delivery', 'Deliver To My Home', 'Choose a delivery area and pay the food amount online.']] as const).map(([value, label, description]) => (
                    <label key={value} className={`flex min-h-20 cursor-pointer gap-3 rounded-[var(--radius-lg)] border p-4 transition-colors ${fulfillment === value ? 'border-[var(--color-accent)] bg-[var(--color-surface-secondary)]' : 'border-[var(--color-border)] hover:border-[var(--color-accent)]'}`}>
                      <input type="radio" name="fulfillment" value={value} checked={fulfillment === value} onChange={() => { setFulfillment(value); if (value === 'delivery') setPaymentMethod('gateway'); else setPaymentMethod('cash'); }} />
                      <span><span className="block font-bold text-[var(--color-text)]">{label}</span><span className="mt-1 block text-xs text-[var(--color-text-secondary)]">{description}</span></span>
                    </label>
                  ))}
                </div>
                {fulfillment === 'pickup' && <p className="sd-inset mt-4 p-3 text-sm text-[var(--color-text)]"><strong>Pickup location:</strong> {content.restaurant_address || 'Please contact the restaurant for pickup location details.'}<br /><span className="text-xs text-[var(--color-text-secondary)]">{content.opening_hours_days || content.operating_hours || ''}</span></p>}
              </section>

              {/* API error */}
              {apiError && (
                <div className="flex items-start gap-3 rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-4 py-3">
                  <AlertCircle size={18} className="text-[var(--color-danger)] flex-shrink-0 mt-0.5" />
                  <p className="text-sm text-[var(--color-danger)]">{apiError}</p>
                </div>
              )}

              {/* Section: Organisation (only for customers who may order for one) */}
              {organisations.length > 0 && (
                <div className="sd-panel space-y-3">
                  <h2 className="font-semibold text-[var(--color-text)] flex items-center gap-2 text-sm uppercase tracking-wide">
                    <Building2 size={15} style={{ color: "var(--color-accent)" }} />
                    Who is this order for?
                  </h2>
                  <select
                    aria-label="Order owner"
                    value={organisationId}
                    onChange={(event) => setOrganisationId(event.target.value)}
                    className={`${inputClass} ${inputNormal}`}
                  >
                    <option value="">Myself (personal order)</option>
                    {organisations.map((organisation) => (
                      <option key={organisation.id} value={organisation.id}>{organisation.name}</option>
                    ))}
                  </select>
                  <p className="text-xs text-[var(--color-text-secondary)]">
                    {organisationId
                      ? `This order will be placed for ${organisations.find((organisation) => String(organisation.id) === organisationId)?.name ?? "the selected organisation"}.`
                      : "This order stays personal to your customer account."}
                  </p>
                </div>
              )}

              {/* Section: Contact */}
              <div className="sd-panel space-y-4">
                <h2 className="font-semibold text-[var(--color-text)] flex items-center gap-2 text-sm uppercase tracking-wide">
                  <User size={15} style={{ color: "var(--color-accent)" }} />
                  Contact Details
                </h2>

                {/* Customer Name */}
                <div>
                  <FieldLabel htmlFor="customer_name" required>
                    Full Name
                  </FieldLabel>
                  <input
                    id="customer_name"
                    type="text"
                    placeholder="e.g. Kwame Mensah"
                    autoComplete="name"
                    className={`${inputClass} ${errors.customer_name ? inputError : inputNormal}`}
                    {...register("customer_name")}
                  />
                  <FieldError message={errors.customer_name?.message} />
                </div>

                {/* Phone */}
                <div>
                  <FieldLabel htmlFor="customer_phone" required>
                    Phone Number
                  </FieldLabel>
                  <div className="relative">
                    <Phone
                      size={15}
                      className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]"
                    />
                    <input
                      id="customer_phone"
                      type="tel"
                      placeholder="024 XXX XXXX or +233 24 XXX XXXX"
                      autoComplete="tel"
                      className={`${inputClass} sd-input--icon ${errors.customer_phone ? inputError : inputNormal}`}
                      {...register("customer_phone")}
                    />
                  </div>
                  <FieldError message={errors.customer_phone?.message} />
                </div>
                {gatewayEnabled && paymentMethod === "gateway" && (
                  <div className="sm:col-span-2">
                    <FieldLabel htmlFor="customer_email" required>Email for payment receipt</FieldLabel>
                    <input id="customer_email" type="email" required value={customerEmail} onChange={(event) => setCustomerEmail(event.target.value)} autoComplete="email" placeholder="you@example.com" className={`${inputClass} ${inputNormal}`} />
                  </div>
                )}
              </div>

              {/* Section: Delivery */}
              {fulfillment === "delivery" && <>
              <div className="sd-panel space-y-4">
                <h2 className="font-semibold text-[var(--color-text)] flex items-center gap-2 text-sm uppercase tracking-wide">
                  <MapPin size={15} style={{ color: "var(--color-accent)" }} />
                  Delivery Details
                </h2>

                {/* Zone */}
                <div>
                  <FieldLabel htmlFor="delivery_zone_id" required>
                    Delivery Zone
                  </FieldLabel>
                  {zonesLoading ? (
                    <div className="flex items-center gap-2 py-2 text-sm text-[var(--color-text-secondary)]">
                      <Loader2 size={14} className="animate-spin" />
                      Loading zones…
                    </div>
                  ) : (
                    <div className="relative">
                      <select
                        id="delivery_zone_id"
                        disabled={zones.length === 0}
                        className={`${inputClass} pr-9 appearance-none ${
                          errors.delivery_zone_id ? inputError : inputNormal
                        }`}
                        {...register("delivery_zone_id")}
                      >
                        <option value="">Select delivery zone…</option>
                        {zones.map((zone) => (
                          <option key={zone.id} value={zone.id}>
                            {zone.name} — GH₵ {parseCurrency(zone.delivery_fee).toFixed(2)} delivery
                          </option>
                        ))}
                      </select>
                      <ChevronDown
                        size={15}
                        className="pointer-events-none absolute right-3 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]"
                      />
                    </div>
                  )}
                  {!zonesLoading && zones.length === 0 && (
                    <p className="mt-1.5 text-xs text-[var(--color-danger)]">
                      {apiError ?? "No delivery zones are currently available."}
                    </p>
                  )}
                  <FieldError message={errors.delivery_zone_id?.message} />
                  {selectedZone?.description && (
                    <p className="mt-1.5 text-xs text-[var(--color-text-secondary)]">
                      {selectedZone.description}
                    </p>
                  )}
                </div>

                {/* Address */}
                <div>
                  <FieldLabel htmlFor="delivery_address" required>
                    Delivery Address
                  </FieldLabel>
                  <textarea
                    id="delivery_address"
                    rows={3}
                    placeholder="House number, street name, landmark or area description…"
                    autoComplete="street-address"
                    className={`${inputClass} resize-none ${
                      errors.delivery_address ? inputError : inputNormal
                    }`}
                    {...register("delivery_address")}
                  />
                  <FieldError message={errors.delivery_address?.message} />
                </div>
              </div>
              </>}

              {/* Section: Notes */}
              <div className="sd-panel space-y-4">
                <h2 className="font-semibold text-[var(--color-text)] flex items-center gap-2 text-sm uppercase tracking-wide">
                  <FileText size={15} style={{ color: "var(--color-accent)" }} />
                  Special Instructions{" "}
                  <span className="text-xs font-normal normal-case text-[var(--color-text-secondary)]">(optional)</span>
                </h2>
                <div>
                  <FieldLabel htmlFor="customer_notes">Order Notes</FieldLabel>
                  <textarea
                    id="customer_notes"
                    rows={3}
                    placeholder="Any special instructions for your order or delivery…"
                    className={`${inputClass} resize-none ${
                      errors.customer_notes ? inputError : inputNormal
                    }`}
                    {...register("customer_notes")}
                  />
                  <FieldError message={errors.customer_notes?.message} />
                </div>
              </div>
            </div>

            {/* ── RIGHT: Order Summary ──────────────────────────────────────── */}
            <aside className="lg:w-80 flex-shrink-0">
              <div className="sticky top-24 space-y-4">
                {fulfillment === "delivery" && <div className="sd-inset px-4 py-3 text-sm"><p className="font-semibold text-[var(--color-text)]">Food is paid online before delivery.</p><p className="text-xs text-[var(--color-text-secondary)]">Choose whether the delivery fee is also included online or collected in cash by authorized delivery staff.</p></div>}

                {/* Order summary card */}
                <div className="sd-card">
                  <div
                    className="border-b border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-4 py-3"
                  >
                    <h2 className="sd-label-lg flex items-center gap-2">
                      <ShoppingCart size={15} />
                      Order Summary
                    </h2>
                  </div>

                  {/* Items */}
                  <div className="divide-y divide-[var(--color-border)]">
                    {cartItems.map((entry) => {
                      const lineTotal = parseCurrency(entry.item.price) * entry.quantity;
                      return (
                        <div key={entry.menu_item_id} className="px-4 py-3 flex items-start gap-3">
                          <div className="flex-1 min-w-0">
                            <p className="text-sm font-medium text-[var(--color-text)] truncate">
                              {entry.item.name}
                            </p>
                            <p className="text-xs text-[var(--color-text-secondary)] mt-0.5">
                              {entry.quantity} × {formatCurrency(parseCurrency(entry.item.price))}
                            </p>
                            {entry.special_instructions && (
                              <p className="text-xs text-[var(--color-text-secondary)] italic mt-0.5 truncate">
                                "{entry.special_instructions}"
                              </p>
                            )}
                          </div>
                          <span className="font-semibold text-sm text-[var(--color-text)] flex-shrink-0">
                            {formatCurrency(lineTotal)}
                          </span>
                        </div>
                      );
                    })}
                  </div>

                  {/* Totals */}
                  <div className="border-t border-[var(--color-border)] px-4 py-4 space-y-2 bg-[var(--color-surface-secondary)]">
                    {fulfillment === "delivery" && <>
                    <div className="flex justify-between text-sm">
                      <span className="text-[var(--color-text-secondary)]">Subtotal</span>
                      <span className="font-medium text-[var(--color-text)]">
                        {formatCurrency(subtotal)}
                      </span>
                    </div>
                    <div className="flex justify-between text-sm">
                      <span className="text-[var(--color-text-secondary)]">Delivery Fee</span>
                      <span
                        className={`font-medium ${
                          selectedZone
                            ? "text-[var(--color-text)]"
                            : "text-[var(--color-text-secondary)] italic"
                        }`}
                      >
                        {selectedZone ? formatCurrency(deliveryFee) : "Select zone"}
                      </span>
                    </div>
                    </>}
                    {fulfillment === "delivery" && <div className="sd-inset space-y-2 p-3">
                      <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Delivery fee payment</p>
                      <label className="flex cursor-pointer items-center gap-2 text-sm"><input type="radio" name="delivery_fee_method" checked={deliveryFeeMethod === "online"} onChange={() => setDeliveryFeeMethod("online")} />Pay fee online with the food</label>
                      <label className="flex cursor-pointer items-center gap-2 text-sm"><input type="radio" name="delivery_fee_method" checked={deliveryFeeMethod === "cash_on_delivery"} onChange={() => setDeliveryFeeMethod("cash_on_delivery")} />Pay fee in cash when the order is delivered</label>
                    </div>}
                    <div className="flex justify-between text-base font-bold border-t border-[var(--color-border)] pt-2 mt-2">
                      <span className="text-[var(--color-text)]">{fulfillment === "delivery" || paymentMethod === "gateway" ? "Pay online" : "Cash at collection"}</span>
                      <span style={{ color: "var(--color-accent)" }}>{fulfillment === "delivery" ? formatCurrency(onlineAmount) : formatCurrency(paymentMethod === "gateway" ? subtotal : subtotal)}</span>
                    </div>
                    {fulfillment === "delivery" && <div className="flex justify-between text-sm"><span className="text-[var(--color-text-secondary)]">Cash on delivery</span><span>{formatCurrency(deliveryFeeMethod === "cash_on_delivery" ? deliveryFee : 0)}</span></div>}
                  </div>
                </div>

                {fulfillment === "pickup" && gatewayEnabled && (
                  <div className="sd-inset space-y-2 p-4">
                    <p className="text-xs font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Payment method</p>
                    <label className="flex cursor-pointer items-center gap-3 rounded-[var(--radius-md)] p-3 transition-colors hover:bg-[var(--color-surface-secondary)]">
                      <input type="radio" name="payment_method" checked={paymentMethod === "cash"} onChange={() => setPaymentMethod("cash")} />
                      <Banknote size={18} className="text-[var(--color-success)]" />
                      <span className="text-sm text-[var(--color-text)]">Pay cash when collecting</span>
                    </label>
                    <label className="flex cursor-pointer items-center gap-3 rounded-[var(--radius-md)] p-3 transition-colors hover:bg-[var(--color-surface-secondary)]">
                      <input type="radio" name="payment_method" checked={paymentMethod === "gateway"} onChange={() => setPaymentMethod("gateway")} />
                      <CreditCard size={18} className="text-[var(--color-accent)]" />
                      <span className="text-sm text-[var(--color-text)]">Pay now with {gatewayName} <span className="text-xs text-[var(--color-text-secondary)]">(card or Mobile Money)</span></span>
                    </label>
                  </div>
                )}

                {fulfillment === "delivery" && !gatewayEnabled && <p role="alert" className="rounded-[var(--radius-md)] border border-[var(--color-border)] bg-[var(--color-surface-secondary)] p-3 text-sm text-[var(--color-danger)]">Online payment is unavailable. Home delivery checkout is paused; choose pickup or try again later.</p>}

                {/* Submit */}
                <button
                  type="submit"
                  disabled={submitting}
                  className="sd-btn sd-btn--solid sd-btn--lg sd-btn--block"
                >
                  {submitting ? (
                    <>
                      <Loader2 size={18} className="animate-spin" />
                      Placing Order…
                    </>
                  ) : (
                    <>
                      {fulfillment === "delivery" || paymentMethod === "gateway" ? <CreditCard size={18} /> : <Banknote size={18} />}
                      {fulfillment === "delivery" ? `Pay food online with ${gatewayName}` : paymentMethod === "gateway" ? `Continue to ${gatewayName} payment` : "Place Pickup Order — Pay Cash"}
                    </>
                  )}
                </button>

                <p className="text-xs text-center text-[var(--color-text-secondary)]">
                  By placing your order you agree to our terms of service
                </p>
              </div>
            </aside>
          </div>
        </form>
        </div>
      </section>
    </div>
  );
}
