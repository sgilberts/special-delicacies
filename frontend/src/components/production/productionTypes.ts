/**
 * Phase 17 — shared shapes and labels for the production, packaging and
 * dispatch workspaces. Mirrors the API payload exactly; nothing here decides
 * what a viewer may see (the backend presenter does that).
 */

export type SourceType = "order" | "catering" | "corporate" | "school";

export type ProductionStatus =
  | "queued"
  | "accepted"
  | "preparing"
  | "preparation_completed"
  | "quality_check"
  | "ready_for_packaging"
  | "packaged"
  | "ready_for_collection"
  | "ready_for_dispatch"
  | "completed"
  | "cancelled";

export type DispatchStatus =
  | "awaiting_dispatch"
  | "assigned"
  | "collected_by_driver"
  | "in_transit"
  | "delivered"
  | "failed";

export type ProductionTimestamps = {
  accepted_at: string | null;
  preparation_started_at: string | null;
  preparation_completed_at: string | null;
  quality_checked_at: string | null;
  packaging_started_at: string | null;
  packaged_at: string | null;
  ready_at: string | null;
  collected_at: string | null;
  dispatched_at: string | null;
  delivery_completed_at: string | null;
  delivery_failed_at: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
};

export type ProductionJob = {
  id: number;
  reference: string;
  source_type: SourceType;
  source_type_label: string;
  source_reference: string;
  order_number: string | null;
  organisation: { name: string; reference: string } | null;
  subject_label: string | null;
  customer_label: string | null;
  fulfilment_method: string;
  fulfilment_date: string | null;
  required_ready_at: string | null;
  service_time: string | null;
  location_label: string | null;
  delivery_zone: string | null;
  delivery_instructions: string | null;
  preparation_notes: string | null;
  priority: string | null;
  status: ProductionStatus;
  status_label: string;
  kitchen_station: string | null;
  assigned_staff: string | null;
  assigned_staff_id: number | null;
  overdue: boolean;
  requires_review: boolean;
  review_reason: string | null;
  safety_warning_count: number;
  has_safety_warnings: boolean;
  item_count: number;
  quantity_total: number;
  dispatch_status: DispatchStatus | null;
  dispatch_status_label: string | null;
  dispatch_assigned_to: string | null;
  dispatch_assigned_to_id: number | null;
  timestamps: ProductionTimestamps;
  delivery_failure_reason: string | null;
  cancelled_reason: string | null;
  next_statuses: ProductionStatus[];
};

export type ProductionItem = {
  id: number;
  position: number;
  item_name: string;
  meal_type: string | null;
  quantity: number;
  student_label: string | null;
  meal_group_label: string | null;
  dietary_profile: string | null;
  notes: string | null;
  packaging_required: boolean;
  packaged_at: string | null;
  package_verified_at: string | null;
  package_verified_by: number | null;
  label_code: string | null;
  label_issued_at: string | null;
  label_issue_count: number;
};

export type DietaryWarning = {
  id: number;
  item_id: number | null;
  subject_label: string | null;
  restriction_type: string | null;
  allergen: string | null;
  severity: string | null;
  ingredients_to_avoid: string | null;
  preparation_instructions: string | null;
  packaging_instructions: string | null;
  cross_contact_instructions: string | null;
  notes: string | null;
  requires_review: boolean;
  acknowledged_at: string | null;
  acknowledged_by: number | null;
};

export type ProductionEvent = {
  id: number;
  event_type: string;
  previous_status: string | null;
  new_status: string | null;
  actor_label: string | null;
  note: string | null;
  metadata: Record<string, unknown> | null;
  created_at: string | null;
};

export type PackageCheck = {
  item_id: number;
  check_type: string;
  passed: boolean;
  verified_by: number | null;
  created_at: string | null;
};

export type ProductionJobDetail = ProductionJob & {
  items: ProductionItem[];
  dietary: DietaryWarning[] | null;
  dietary_recorded: boolean;
  dietary_notice: string;
  history: ProductionEvent[];
  package_checks: PackageCheck[];
};

export type ProductionSummary = {
  counts: Record<string, number>;
  today: { due: number; completed: number };
  overdue: number;
  awaiting_packaging: number;
  awaiting_dispatch_assignment: number;
  in_transit: number;
  safety_critical_open: number;
  exceptions: {
    requires_review: number;
    no_items: number;
    failed_deliveries: number;
    cancelled_source: number;
  };
  notice: string;
};

export type ProductionLabel = {
  label_code: string;
  production_reference: string;
  source_type: SourceType;
  batch_reference: string;
  school_or_organisation: string | null;
  delivery_date: string | null;
  student_identifier: string | null;
  class_or_group: string | null;
  meal_description: string;
  meal_type: string | null;
  quantity: number;
  dietary_requirements: string[];
  allergens: string[];
  safety_critical: boolean;
  handling_instructions: string[];
  cross_contact_instructions: string[];
  issued_at: string | null;
  issue_count: number;
  notice: string;
};

export type ProductionStaff = { id: number; name: string; email: string };

export const SOURCE_OPTIONS: { value: SourceType; label: string }[] = [
  { value: "order", label: "Restaurant orders" },
  { value: "catering", label: "Catering orders" },
  { value: "corporate", label: "Corporate meals" },
  { value: "school", label: "School meals" },
];

export const STATUS_LABELS: Record<string, string> = {
  queued: "Queued",
  accepted: "Accepted",
  preparing: "Preparing",
  preparation_completed: "Preparation completed",
  quality_check: "Quality check",
  ready_for_packaging: "Ready for packaging",
  packaged: "Packaged",
  ready_for_collection: "Ready for collection",
  ready_for_dispatch: "Ready for dispatch",
  completed: "Completed",
  cancelled: "Cancelled",
};

export const FULFILMENT_LABELS: Record<string, string> = {
  pickup: "Customer pickup",
  collection: "Collection",
  delivery: "Delivery",
  service: "On-site service",
};

export const DISPATCH_LABELS: Record<string, string> = {
  awaiting_dispatch: "Awaiting dispatch",
  assigned: "Assigned",
  collected_by_driver: "Collected by delivery staff",
  in_transit: "In transit",
  delivered: "Delivered",
  failed: "Failed delivery",
};

export const DISPATCH_SEQUENCE: DispatchStatus[] = [
  "awaiting_dispatch",
  "assigned",
  "collected_by_driver",
  "in_transit",
  "delivered",
];

/** Statuses that mean the kitchen still has work to do. */
export const OPEN_STATUSES: ProductionStatus[] = [
  "queued",
  "accepted",
  "preparing",
  "preparation_completed",
  "quality_check",
  "ready_for_packaging",
  "packaged",
  "ready_for_collection",
  "ready_for_dispatch",
];

export function isOpen(status: string): boolean {
  return (OPEN_STATUSES as string[]).includes(status);
}

export function formatDateTime(value: string | null): string {
  if (!value) return "—";
  return new Date(value).toLocaleString(undefined, {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

export function formatDateOnly(value: string | null): string {
  if (!value) return "—";
  const date = new Date(`${value}T00:00:00`);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "numeric" });
}

/** Status tone expressed as a token pair; always paired with a text label. */
export function statusTone(status: string): { bg: string; text: string } {
  if (status === "cancelled") return { bg: "bg-[var(--color-danger)]/10", text: "text-[var(--color-danger)]" };
  if (status === "completed") return { bg: "bg-[var(--color-success,rgba(22,163,74,0.12))]", text: "text-[var(--color-text)]" };
  if (status === "preparing" || status === "preparation_completed" || status === "quality_check") {
    return { bg: "bg-[var(--color-accent)]/15", text: "text-[var(--color-text)]" };
  }
  if (status === "ready_for_collection" || status === "ready_for_dispatch" || status === "packaged") {
    return { bg: "bg-[var(--color-accent)]/25", text: "text-[var(--color-text)]" };
  }
  return { bg: "bg-[var(--color-surface-muted,rgba(0,0,0,0.05))]", text: "text-[var(--color-text-secondary)]" };
}

export const cardClass = "rounded-2xl border bg-[var(--color-surface)] p-5";
export const borderStyle = { borderColor: "var(--color-border)" } as const;
export const fieldClass =
  "min-h-11 rounded-xl border bg-[var(--color-surface)] px-3 text-sm text-[var(--color-text)] outline-none focus:border-[var(--color-accent)]";
export const buttonClass =
  "inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border px-4 text-sm font-semibold text-[var(--color-text)] disabled:cursor-not-allowed disabled:opacity-50";
export const primaryButtonClass =
  "inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-[var(--color-accent-contrast,#fff)] disabled:cursor-not-allowed disabled:opacity-50";
