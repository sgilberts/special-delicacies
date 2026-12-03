import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import { formatDate, occurrenceStatusLabels } from "@/components/school/orderTypes";

type SafetyWarning = {
  meal_name: string;
  meal_type: string | null;
  quantity: number;
  meal_group: string | null;
  student_label: string | null;
  subject_label: string | null;
  restriction_type: string | null;
  allergen: string | null;
  ingredients_to_avoid: string | null;
  preparation_instructions: string | null;
  packaging_instructions: string | null;
  cross_contact_instructions: string | null;
  notes: string | null;
};

type Allocation = {
  label: string;
  meal_group: string | null;
  student_label: string | null;
  quantity: number;
  dietary_profile: string | null;
  safety_critical: boolean;
  safety_instructions: SafetyWarning[];
};

type Meal = {
  item_name: string;
  meal_type: string | null;
  total_quantity: number;
  allocations: Allocation[];
  safety_instructions: SafetyWarning[];
  advisory_instructions: SafetyWarning[];
  packaging_instructions: string[];
  preparation_instructions: string[];
};

type Occurrence = {
  day_id: number;
  fulfilment_method: string;
  delivery_location: string | null;
  delivery_address: string | null;
  delivery_zone: string | null;
  delivery_instructions: string | null;
  dispatch_status: string;
  dispatched_at: string | null;
  completed_at: string | null;
  meals: { item_name: string; quantity: number }[];
};

type ProductionOrder = {
  reference: string;
  ordering_status: string;
  preparation_status: string | null;
  meals: Meal[];
  safety_warnings: SafetyWarning[];
  occurrences: Occurrence[];
};

type ProductionSchool = {
  organisation: { id: number; name: string; reference: string } | null;
  packaging_instructions: string | null;
  labelling_instructions: string[];
  orders: ProductionOrder[];
};

type ProductionSheet = {
  service_date: string;
  totals: { meals: number; safety_critical_allocations: number };
  schools: ProductionSchool[];
  notice: string;
};

const border = { borderColor: "var(--color-border)" } as const;
const card = "space-y-4 rounded-2xl border bg-[var(--color-surface)] p-5";
const field = "min-h-10 rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";

const orderStatusLabels: Record<string, string> = {
  pending_approval: "Awaiting approval",
  approved: "Approved",
  rejected: "Rejected",
  cancelled: "Cancelled",
};

function warningDetails(warning: SafetyWarning): string[] {
  return [
    warning.ingredients_to_avoid ? `Avoid: ${warning.ingredients_to_avoid}` : null,
    warning.preparation_instructions ? `Preparation: ${warning.preparation_instructions}` : null,
    warning.packaging_instructions ? `Packaging: ${warning.packaging_instructions}` : null,
    warning.cross_contact_instructions ? `Cross-contact: ${warning.cross_contact_instructions}` : null,
    warning.notes ? `Notes: ${warning.notes}` : null,
  ].filter(Boolean) as string[];
}

function WarningCard({ warning }: { warning: SafetyWarning }) {
  const details = warningDetails(warning);
  return (
    <li className="rounded-xl border border-[var(--color-danger)]/40 bg-[var(--color-danger)]/10 p-3">
      <div className="flex flex-wrap items-center gap-2 text-xs">
        <span className="rounded-full bg-[var(--color-danger)] px-2 py-0.5 font-bold uppercase tracking-wide text-white">Safety critical</span>
        <span className="font-semibold text-[var(--color-text)]">{warning.meal_name}</span>
        <span className="text-[var(--color-text-secondary)]">
          · {warning.allergen ?? warning.restriction_type ?? "Dietary instruction"}
        </span>
        <span className="text-[var(--color-text-secondary)]">
          · {warning.student_label ?? warning.subject_label ?? "Whole school"} · {warning.quantity} portion{warning.quantity === 1 ? "" : "s"}
        </span>
      </div>
      {details.length > 0 && (
        <ul className="mt-1 space-y-0.5 text-xs text-[var(--color-text-secondary)]">
          {details.map((detail) => <li key={detail}>{detail}</li>)}
        </ul>
      )}
    </li>
  );
}

export default function AdminSchoolProductionPage() {
  const [serviceDate, setServiceDate] = useState(() => new Date().toISOString().slice(0, 10));
  const [sheet, setSheet] = useState<ProductionSheet | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  const load = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const response = await api.get<{ data: ProductionSheet }>("/admin/school-orders/production", {
        params: { service_date: serviceDate },
      });
      setSheet(response.data.data);
    } catch {
      setError("The school production sheet could not be loaded. Check your permissions.");
    } finally {
      setLoading(false);
    }
  }, [serviceDate]);

  useEffect(() => {
    void load();
  }, [load]);

  return (
    <main className="mx-auto max-w-5xl space-y-5 px-4 py-6 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/admin/school-orders" className="text-sm font-semibold text-[var(--color-accent)]">← School orders</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">School kitchen production</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Aggregate meals and every safety-critical instruction for one service date.</p>
        </div>
        <label className="text-xs font-semibold uppercase tracking-wide text-[var(--color-text-secondary)]">
          Service date
          <input type="date" className={`${field} mt-1 block`} style={border} value={serviceDate} onChange={(event) => setServiceDate(event.target.value)} />
        </label>
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading the production sheet…</p>}

      {!loading && sheet && (
        <>
          <section className={`${card} flex flex-wrap items-center justify-between gap-3`} style={border}>
            <div>
              <p className="text-sm font-semibold text-[var(--color-text)]">{formatDate(sheet.service_date)}</p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {sheet.schools.length} school{sheet.schools.length === 1 ? "" : "s"} with approved orders
              </p>
            </div>
            <div className="flex flex-wrap gap-2 text-xs font-semibold">
              <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-3 py-1 text-[var(--color-text-secondary)]">
                {sheet.totals.meals} meals
              </span>
              <span
                className={`rounded-full px-3 py-1 ${
                  sheet.totals.safety_critical_allocations > 0
                    ? "bg-[var(--color-danger)]/10 text-[var(--color-danger)]"
                    : "bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] text-[var(--color-text-secondary)]"
                }`}
              >
                {sheet.totals.safety_critical_allocations} safety-critical allocations
              </span>
            </div>
          </section>

          {sheet.schools.length === 0 && (
            <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={border}>
              No approved school meals are scheduled for this date.
            </p>
          )}

          {sheet.schools.map((school) => (
            <section key={school.organisation?.id ?? school.organisation?.reference} className={card} style={border}>
              <div>
                <h2 className="text-lg font-bold text-[var(--color-text)]">{school.organisation?.name ?? "School"}</h2>
                <p className="text-xs text-[var(--color-text-secondary)]">{school.organisation?.reference}</p>
              </div>

              {(school.packaging_instructions || school.labelling_instructions.length > 0) && (
                <div className="rounded-xl border p-3 text-xs" style={border}>
                  {school.packaging_instructions && (
                    <p><span className="font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Packaging:</span> {school.packaging_instructions}</p>
                  )}
                  {school.labelling_instructions.length > 0 && (
                    <p className="mt-1"><span className="font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">Labelling:</span> {school.labelling_instructions.join(" · ")}</p>
                  )}
                </div>
              )}

              {school.orders.map((order) => (
                <div key={order.reference} className="space-y-3 border-t pt-3" style={border}>
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div>
                      <p className="font-bold text-[var(--color-text)]">{order.reference}</p>
                      <p className="text-xs text-[var(--color-text-secondary)]">
                        {orderStatusLabels[order.ordering_status] ?? order.ordering_status}
                        {order.preparation_status ? ` · preparation: ${order.preparation_status.replaceAll("_", " ")}` : ""}
                      </p>
                    </div>
                    {order.safety_warnings.length > 0 && (
                      <span className="rounded-full bg-[var(--color-danger)] px-3 py-1 text-xs font-bold text-white">
                        {order.safety_warnings.length} safety critical
                      </span>
                    )}
                  </div>

                  <div className="space-y-2">
                    {order.meals.map((meal, index) => (
                      <div key={`${meal.item_name}-${meal.meal_type ?? ""}-${index}`} className="space-y-1 rounded-xl border p-3" style={border}>
                        <div className="flex flex-wrap items-baseline justify-between gap-2">
                          <p className="font-semibold text-[var(--color-text)]">
                            {meal.item_name}
                            {meal.meal_type && <span className="ml-2 text-xs font-normal text-[var(--color-text-secondary)]">{meal.meal_type}</span>}
                          </p>
                          <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-2 py-0.5 text-xs font-bold text-[var(--color-text)]">
                            {meal.total_quantity} portion{meal.total_quantity === 1 ? "" : "s"}
                          </span>
                        </div>
                        <ul className="space-y-0.5 text-xs text-[var(--color-text-secondary)]">
                          {meal.allocations.map((allocation, allocationIndex) => (
                            <li key={allocationIndex} className="flex flex-wrap justify-between gap-2">
                              <span>
                                {allocation.label}
                                {allocation.safety_critical && <span className="ml-1 font-bold text-[var(--color-danger)]">· safety critical</span>}
                              </span>
                              <span className="font-semibold text-[var(--color-text)]">{allocation.quantity}</span>
                            </li>
                          ))}
                        </ul>
                        {meal.packaging_instructions.length > 0 && (
                          <p className="text-xs text-[var(--color-text-secondary)]">Packaging: {meal.packaging_instructions.join(" · ")}</p>
                        )}
                        {meal.preparation_instructions.length > 0 && (
                          <p className="text-xs text-[var(--color-text-secondary)]">Preparation: {meal.preparation_instructions.join(" · ")}</p>
                        )}
                      </div>
                    ))}
                  </div>

                  {order.safety_warnings.length > 0 && (
                    <div>
                      <h4 className="text-xs font-bold uppercase tracking-wide text-[var(--color-danger)]">Safety-critical instructions</h4>
                      <ul className="mt-1 space-y-1">
                        {order.safety_warnings.map((warning, index) => (
                          <WarningCard key={`${warning.meal_name}-${index}`} warning={warning} />
                        ))}
                      </ul>
                    </div>
                  )}

                  <div className="space-y-2">
                    {order.occurrences.map((occurrence) => (
                      <div key={occurrence.day_id} className="flex flex-wrap items-start justify-between gap-2 text-xs">
                        <div>
                          <p className="font-semibold text-[var(--color-text)]">
                            {occurrence.fulfilment_method === "delivery" ? "Delivery" : "Collection"}
                            {occurrence.delivery_location ? ` · ${occurrence.delivery_location}` : ""}
                            {occurrence.delivery_zone ? ` · ${occurrence.delivery_zone}` : ""}
                          </p>
                          {occurrence.delivery_address && <p className="text-[var(--color-text-secondary)]">{occurrence.delivery_address}</p>}
                          {occurrence.delivery_instructions && <p className="text-[var(--color-text-secondary)]">Instructions: {occurrence.delivery_instructions}</p>}
                          <p className="text-[var(--color-text-secondary)]">
                            {occurrence.meals.map((meal) => `${meal.quantity} × ${meal.item_name}`).join(", ")}
                          </p>
                        </div>
                        <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-2 py-0.5 font-semibold text-[var(--color-text-secondary)]">
                          {occurrenceStatusLabels[occurrence.dispatch_status] ?? occurrence.dispatch_status}
                        </span>
                      </div>
                    ))}
                  </div>
                </div>
              ))}
            </section>
          ))}

          <p className="rounded-xl border bg-[var(--color-surface)] p-4 text-xs text-[var(--color-text-secondary)]" style={border}>
            {sheet.notice}
          </p>
        </>
      )}
    </main>
  );
}
