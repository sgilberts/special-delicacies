export type SchoolOrderInstruction = {
  source_type: string;
  subject_label: string | null;
  student_label: string | null;
  restriction_type: string | null;
  allergen: string | null;
  severity: string;
  ingredients_to_avoid: string | null;
  preparation_instructions: string | null;
  packaging_instructions: string | null;
  cross_contact_instructions: string | null;
  notes: string | null;
};

export type SchoolOrderItem = {
  id: number;
  item_name: string;
  meal_type: string | null;
  unit_price: string;
  quantity: number;
  line_total: string;
  dietary_profile: string | null;
  meal_group: { id: number; label: string } | null;
  student_label: string | null;
  notes: string | null;
  dietary_instructions: SchoolOrderInstruction[];
  safety_critical: boolean;
};

export type SchoolOrderDay = {
  id: number;
  occurrence: string | null;
  service_date: string | null;
  fulfilment_method: string;
  status: string;
  delivery_location: { id: number; label: string } | null;
  delivery_zone_id: number | null;
  delivery_zone: string | null;
  delivery_address: string | null;
  delivery_fee: string;
  delivery_instructions: string | null;
  dispatched_at: string | null;
  completed_at: string | null;
  items: SchoolOrderItem[];
};

export type SchoolOrderQuotation = {
  id: number;
  document_number: string;
  status: string;
  revision: number;
  total: string;
  expiry_date: string | null;
  issued_at: string | null;
  terms: string | null;
  lines: { description: string; detail: string | null; quantity: number; unit_price: string; line_total: string }[];
};

export type SchoolOrder = {
  id: number;
  reference: string;
  status: string;
  ordering_status: string;
  approval_required: boolean;
  organisation: { id: number; name: string; reference: string } | null;
  organisation_status?: string | null;
  weekly_menu: { id: number; title: string; week_start: string | null; week_end: string | null } | null;
  contact_name: string;
  contact_phone: string;
  contact_email: string | null;
  notes: string | null;
  internal_notes?: string | null;
  subtotal: string;
  delivery_fee: string;
  delivery_breakdown: {
    id: number;
    occurrence: string | null;
    service_date: string | null;
    delivery_location_id: number | null;
    delivery_location: string | null;
    delivery_zone_id: number | null;
    delivery_zone: string | null;
    delivery_address: string | null;
    delivery_fee: string;
    status: string;
  }[];
  service_date_count: number;
  total: string;
  currency: string;
  fulfilment_status: string;
  payment_status: string;
  days: SchoolOrderDay[];
  dietary_summary: {
    safety_critical_count: number;
    advisory_count: number;
    allergens: string[];
    safety_critical: SchoolOrderInstruction[];
    advisory: SchoolOrderInstruction[];
    notice: string;
  };
  order: { id: number; order_number: string; status: string; payment_status: string } | null;
  invoice: { id: number; document_number: string; status: string; total: string; currency: string } | null;
  quotation: SchoolOrderQuotation | null;
  financials: {
    currency: string;
    invoice_total: string;
    allocated_amount: string;
    credit_applied_amount: string;
    settled_amount: string;
    outstanding_balance: string;
    payment_state: string;
  };
  history: { action: string; actor_type: string; from_status: string | null; to_status: string | null; created_at: string | null; metadata: Record<string, unknown> | null }[];
  submitted_by: string | null;
  approved_by: string | null;
  assigned_staff?: { id: number; name: string } | null;
  submitted_at: string | null;
  approved_at: string | null;
  rejected_at: string | null;
  rejection_reason: string | null;
  created_at: string | null;
  abilities?: { approve: boolean; reject: boolean; cancel: boolean; respond_quotation: boolean };
};

export const orderStatusLabels: Record<string, string> = {
  pending_approval: "Awaiting approval",
  approved: "Approved",
  rejected: "Rejected",
  cancelled: "Cancelled",
};

export const paymentStatusLabels: Record<string, string> = {
  unpaid: "Unpaid",
  partially_paid: "Part paid",
  fully_paid: "Paid",
};

export const fulfilmentStatusLabels: Record<string, string> = {
  scheduled: "Scheduled",
  in_progress: "In progress",
  completed: "Completed",
};

export const occurrenceStatusLabels: Record<string, string> = {
  scheduled: "Scheduled",
  dispatched: "Dispatched",
  completed: "Completed",
};

export const instructionSourceLabels: Record<string, string> = {
  school: "School-wide",
  group: "Meal group",
  student: "Student",
};

export const quotationStatusLabels: Record<string, string> = {
  draft: "Being prepared",
  issued: "Awaiting your response",
  accepted: "Accepted",
  declined: "Revision requested",
  expired: "Expired",
  cancelled: "Cancelled",
};

export const orderActionLabels: Record<string, string> = {
  submitted: "Submitted",
  auto_approved: "Auto-approved (no approval required)",
  approved: "Approved",
  rejected: "Rejected",
  cancelled: "Cancelled",
  internal_updated: "Internal planning updated",
  occurrence_scheduled: "Delivery scheduled",
  occurrence_dispatched: "Delivery dispatched",
  occurrence_completed: "Delivery completed",
  order_created: "Kitchen order created",
  invoice_issued: "Invoice issued",
  quotation_prepared: "Quotation prepared",
  quotation_revised: "Quotation revised",
  quotation_issued: "Quotation issued",
  quotation_accepted: "Quotation accepted",
  quotation_declined: "Revision requested",
};

export function actionLabel(action: string): string {
  return orderActionLabels[action] ?? action.replaceAll("_", " ");
}

export function formatMoney(value: string | null | undefined): string {
  return `GH₵ ${value ?? "0.00"}`;
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return "—";
  return new Date(`${value.slice(0, 10)}T00:00:00Z`).toLocaleDateString(undefined, {
    weekday: "short",
    day: "numeric",
    month: "short",
    year: "numeric",
    timeZone: "UTC",
  });
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return "—";
  return new Date(value).toLocaleString(undefined, { dateStyle: "medium", timeStyle: "short" });
}
