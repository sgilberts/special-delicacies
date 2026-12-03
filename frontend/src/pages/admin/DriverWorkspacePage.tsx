import { useCallback, useEffect, useState } from "react";
import { AlertTriangle, CheckCircle2, MapPin, PackageCheck, Phone, RefreshCw, Truck } from "lucide-react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { hasAnyPermission } from "@/lib/permissionAccess";
import { usePrompt } from "@/components/ui/ConfirmDialog";
import { useToast } from "@/components/ui/useToast";
import { apiMessage, formatWhen } from "@/lib/deliveryApi";

const cardClass = "rounded-2xl border bg-[var(--color-surface)] p-4";
const borderStyle = { borderColor: "var(--color-border)" } as const;
const fieldClass =
  "min-h-12 w-full rounded-xl border bg-[var(--color-surface)] px-3 text-base text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
const buttonClass =
  "inline-flex min-h-12 items-center justify-center gap-2 rounded-xl border px-4 text-base font-semibold text-[var(--color-text)] disabled:cursor-not-allowed disabled:opacity-50";
const primaryButtonClass =
  "inline-flex min-h-12 w-full items-center justify-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 text-base font-semibold text-[var(--color-accent-contrast,#fff)] disabled:cursor-not-allowed disabled:opacity-50";

type DeliveryItem = { name: string | null; quantity: number };

type DriverDelivery = {
  id: number;
  reference: string;
  order_number: string | null;
  dispatch_status: string;
  dispatch_label: string | null;
  customer_label: string | null;
  customer_phone: string | null;
  delivery_address: string | null;
  delivery_zone: string | null;
  delivery_instructions: string | null;
  required_ready_at: string | null;
  accepted_at: string | null;
  arrived_at: string | null;
  collected_at: string | null;
  delivered_at: string | null;
  items: DeliveryItem[];
  cash_delivery_fee_due: boolean;
  cash_delivery_fee_amount: string | null;
  has_proof: boolean;
  exceptions: { id: number; category_label: string; description: string; resolution_status: string }[];
};

type Board = {
  current: DriverDelivery | null;
  sections: Record<string, DriverDelivery[]>;
  counts: Record<string, number>;
};

const EXCEPTION_CATEGORIES = [
  ["customer_unavailable", "Customer unavailable"],
  ["incorrect_address", "Incorrect or incomplete address"],
  ["customer_unreachable", "Customer unreachable"],
  ["access_restriction", "Access restriction"],
  ["area_issue", "Delivery area issue"],
  ["vehicle_issue", "Vehicle or driver issue"],
  ["order_damage", "Order damage"],
  ["customer_refusal", "Customer refusal"],
  ["other", "Other authorised exception"],
] as const;

/** Phase 24 (P24.5, P24.7) — the driver's mobile-first delivery workspace. */
export default function DriverWorkspacePage() {
  const { user } = useAuth();
  const prompt = usePrompt();
  const { success, error: toastError } = useToast();
  const permissions = user?.permissions ?? [];

  const [board, setBoard] = useState<Board | null>(null);
  const [busy, setBusy] = useState(false);
  const [exceptionFor, setExceptionFor] = useState<number | null>(null);
  const [exceptionForm, setExceptionForm] = useState({ category: "customer_unavailable", description: "", fail: false });
  const [completeFor, setCompleteFor] = useState<number | null>(null);
  const [completeForm, setCompleteForm] = useState({ recipient_name: "", notes: "" });

  const can = (permission: string) => hasAnyPermission(permissions, [permission], user?.roles);

  const load = useCallback(async () => {
    setBusy(true);
    try {
      const response = await api.get("/driver/deliveries");
      setBoard(response.data.data);
    } catch (error) {
      toastError(apiMessage(error, "Could not load your deliveries."));
    } finally {
      setBusy(false);
    }
  }, [toastError]);

  useEffect(() => {
    void load();
  }, [load]);

  const act = async (delivery: DriverDelivery, action: string, body?: Record<string, unknown>) => {
    try {
      await api.post(`/driver/deliveries/${delivery.id}/${action}`, body ?? {});
      success("Delivery updated.");
      await load();
    } catch (error) {
      toastError(apiMessage(error, "Could not update the delivery."));
    }
  };

  const reportProgress = async (delivery: DriverDelivery) => {
    const note = await prompt({ title: "Progress note", message: "What is happening with this delivery?", label: "Note", confirmLabel: "Save note" });
    if (!note?.trim()) return;
    await act(delivery, "progress", { note });
  };

  const submitComplete = async (delivery: DriverDelivery) => {
    if (completeForm.recipient_name.trim().length < 2) {
      toastError("Record who received the delivery.");
      return;
    }
    await act(delivery, "complete", { recipient_name: completeForm.recipient_name, notes: completeForm.notes || undefined });
    setCompleteFor(null);
    setCompleteForm({ recipient_name: "", notes: "" });
  };

  const submitException = async (delivery: DriverDelivery) => {
    if (exceptionForm.description.trim().length < 5) {
      toastError("Describe the problem in a few words.");
      return;
    }
    await act(delivery, "exception", exceptionForm);
    setExceptionFor(null);
    setExceptionForm({ category: "customer_unavailable", description: "", fail: false });
  };

  const current = board?.current ?? null;

  const primaryAction = (delivery: DriverDelivery) => {
    if (delivery.dispatch_status === "assigned") {
      if (!delivery.accepted_at && can("driver.deliveries.accept")) {
        return { label: "Accept delivery", run: () => act(delivery, "accept") };
      }
      if (!delivery.arrived_at && can("driver.deliveries.update")) {
        return { label: "I have arrived at the restaurant", run: () => act(delivery, "arrive") };
      }
      if (can("driver.deliveries.collect")) {
        return { label: "Collect order", run: () => act(delivery, "collect") };
      }
    }
    if (delivery.dispatch_status === "collected_by_driver" && can("driver.deliveries.update")) {
      return { label: "Start delivery", run: () => act(delivery, "start") };
    }
    if (delivery.dispatch_status === "in_transit" && can("driver.deliveries.complete")) {
      return { label: "Complete delivery", run: () => setCompleteFor(delivery.id) };
    }
    return null;
  };

  return (
    <div className="mx-auto w-full max-w-2xl space-y-4 pb-10">
      <header className="flex items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-semibold text-[var(--color-text)]">My Deliveries</h1>
          <p className="text-sm text-[var(--color-text-muted)]">
            {board?.counts.assigned ?? 0} assigned · {board?.counts.collected ?? 0} collected · {board?.counts.in_transit ?? 0} on the way
          </p>
        </div>
        <button type="button" className={buttonClass} style={borderStyle} onClick={() => void load()} disabled={busy}>
          <RefreshCw className={`h-4 w-4 ${busy ? "animate-spin" : ""}`} aria-hidden />
          <span className="sr-only">Refresh</span>
        </button>
      </header>

      {!current && (
        <section className={cardClass} style={borderStyle}>
          <p className="flex items-center gap-2 text-sm text-[var(--color-text-muted)]">
            <CheckCircle2 className="h-4 w-4" /> No delivery is waiting for you right now.
          </p>
        </section>
      )}

      {current && (
        <section className={cardClass} style={borderStyle} aria-label="Current delivery">
          <div className="flex items-start justify-between gap-2">
            <div className="min-w-0">
              <p className="text-xs uppercase tracking-wide text-[var(--color-text-muted)]">Current delivery</p>
              <p className="truncate text-lg font-semibold text-[var(--color-text)]">{current.reference}</p>
              <p className="truncate text-sm text-[var(--color-text-muted)]">
                {current.customer_label ?? "Customer"} · {current.dispatch_label ?? current.dispatch_status}
              </p>
            </div>
            <Truck className="h-6 w-6 shrink-0 text-[var(--color-text-muted)]" aria-hidden />
          </div>

          <p className="mt-3 flex items-start gap-2 text-sm text-[var(--color-text)]">
            <MapPin className="mt-0.5 h-4 w-4 shrink-0" aria-hidden /> {current.delivery_address ?? "Address withheld"}
          </p>
          {current.customer_phone && (
            <a href={`tel:${current.customer_phone}`} className="mt-2 inline-flex items-center gap-2 text-sm font-semibold text-[var(--color-accent)]">
              <Phone className="h-4 w-4" aria-hidden /> {current.customer_phone}
            </a>
          )}
          {current.delivery_instructions && (
            <p className="mt-2 rounded-xl border p-2 text-sm text-[var(--color-text)]" style={borderStyle}>
              {current.delivery_instructions}
            </p>
          )}

          {current.cash_delivery_fee_due && (
            <p className="mt-2 rounded-xl border p-2 text-sm font-semibold text-[var(--color-text)]" style={borderStyle}>
              Collect GHS {current.cash_delivery_fee_amount} delivery fee on delivery.
            </p>
          )}

          {current.items.length > 0 && (
            <ul className="mt-3 space-y-1 text-sm text-[var(--color-text)]">
              {current.items.map((item, index) => (
                <li key={`${item.name}-${index}`} className="flex justify-between gap-2">
                  <span>{item.name ?? "Item"}</span>
                  <span className="font-semibold">×{item.quantity}</span>
                </li>
              ))}
            </ul>
          )}

          <div className="mt-4 space-y-2">
            {(() => {
              const action = primaryAction(current);
              return action ? (
                <button type="button" className={primaryButtonClass} onClick={() => void action.run()}>
                  {action.label}
                </button>
              ) : null;
            })()}

            {current.dispatch_status === "in_transit" && completeFor === current.id && (
              <div className="space-y-2 rounded-xl border p-3" style={borderStyle}>
                <label className="block text-sm text-[var(--color-text-muted)]">
                  Received by
                  <input
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={completeForm.recipient_name}
                    onChange={(event) => setCompleteForm({ ...completeForm, recipient_name: event.target.value })}
                    placeholder="Recipient name"
                  />
                </label>
                <label className="block text-sm text-[var(--color-text-muted)]">
                  Notes (optional)
                  <input
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={completeForm.notes}
                    onChange={(event) => setCompleteForm({ ...completeForm, notes: event.target.value })}
                  />
                </label>
                <button type="button" className={primaryButtonClass} onClick={() => void submitComplete(current)}>
                  Confirm delivery
                </button>
              </div>
            )}

            <div className="flex flex-wrap gap-2">
              {can("driver.deliveries.update") && current.dispatch_status !== "delivered" && (
                <button type="button" className={`${buttonClass} flex-1`} style={borderStyle} onClick={() => void reportProgress(current)}>
                  Add progress note
                </button>
              )}
              {can("driver.deliveries.report_exception") && current.dispatch_status !== "delivered" && (
                <button
                  type="button"
                  className={`${buttonClass} flex-1`}
                  style={borderStyle}
                  onClick={() => setExceptionFor(exceptionFor === current.id ? null : current.id)}
                >
                  <AlertTriangle className="h-4 w-4" aria-hidden /> Report a problem
                </button>
              )}
            </div>

            {exceptionFor === current.id && (
              <div className="space-y-2 rounded-xl border p-3" style={borderStyle}>
                <label className="block text-sm text-[var(--color-text-muted)]">
                  Category
                  <select
                    className={`${fieldClass} mt-1`}
                    style={borderStyle}
                    value={exceptionForm.category}
                    onChange={(event) => setExceptionForm({ ...exceptionForm, category: event.target.value })}
                  >
                    {EXCEPTION_CATEGORIES.map(([value, label]) => (
                      <option key={value} value={value}>
                        {label}
                      </option>
                    ))}
                  </select>
                </label>
                <label className="block text-sm text-[var(--color-text-muted)]">
                  What happened
                  <textarea
                    className={`${fieldClass} mt-1 min-h-24`}
                    style={borderStyle}
                    value={exceptionForm.description}
                    onChange={(event) => setExceptionForm({ ...exceptionForm, description: event.target.value })}
                  />
                </label>
                <label className="flex items-center gap-2 text-sm text-[var(--color-text)]">
                  <input
                    type="checkbox"
                    className="h-5 w-5"
                    checked={exceptionForm.fail}
                    onChange={(event) => setExceptionForm({ ...exceptionForm, fail: event.target.checked })}
                  />
                  The delivery could not be completed
                </label>
                <button type="button" className={primaryButtonClass} onClick={() => void submitException(current)}>
                  Submit report
                </button>
              </div>
            )}
          </div>
        </section>
      )}

      {(["assigned", "collected", "in_transit"] as const).map((section) => {
        const rows = board?.sections[section] ?? [];
        if (rows.length === 0) return null;
        return (
          <section key={section} className="space-y-2" aria-label={`${section} deliveries`}>
            <h2 className="text-sm font-semibold uppercase tracking-wide text-[var(--color-text-muted)]">{section.replace(/_/g, " ")}</h2>
            {rows.map((delivery) => (
              <article key={delivery.id} className={cardClass} style={borderStyle}>
                <div className="flex items-start justify-between gap-2">
                  <div className="min-w-0">
                    <p className="truncate font-semibold text-[var(--color-text)]">{delivery.reference}</p>
                    <p className="truncate text-xs text-[var(--color-text-muted)]">
                      {delivery.customer_label ?? "Customer"} · {delivery.delivery_zone ?? "no zone"}
                    </p>
                  </div>
                  <span className="rounded-full border px-2 py-1 text-xs" style={borderStyle}>
                    {delivery.dispatch_label ?? delivery.dispatch_status}
                  </span>
                </div>
                <p className="mt-2 truncate text-sm text-[var(--color-text)]">{delivery.delivery_address ?? "Address withheld"}</p>
                {delivery.cash_delivery_fee_due && (
                  <p className="mt-1 text-xs font-semibold text-[var(--color-text)]">Cash fee due: GHS {delivery.cash_delivery_fee_amount}</p>
                )}
              </article>
            ))}
          </section>
        );
      })}

      {(board?.sections.completed?.length ?? 0) > 0 && (
        <section className="space-y-2" aria-label="Completed deliveries">
          <h2 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-[var(--color-text-muted)]">
            <PackageCheck className="h-4 w-4" aria-hidden /> Completed today
          </h2>
          {board?.sections.completed.slice(0, 5).map((delivery) => (
            <article key={delivery.id} className={cardClass} style={borderStyle}>
              <p className="font-semibold text-[var(--color-text)]">{delivery.reference}</p>
              <p className="text-xs text-[var(--color-text-muted)]">Delivered {formatWhen(delivery.delivered_at)}</p>
            </article>
          ))}
        </section>
      )}
    </div>
  );
}
