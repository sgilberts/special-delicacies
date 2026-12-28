export type ReservationStatus =
  | "pending"
  | "awaiting_payment"
  | "confirmed"
  | "declined"
  | "cancelled"
  | "expired"
  | "completed";

export interface ReservationFinancials {
  currency: string;
  price_total: string;
  deposit_percentage: string;
  deposit_required: string;
  amount_paid: string;
  deposit_outstanding: string;
  balance: string;
}

export interface ReservationTableRef {
  id: number | null;
  table_number: string | null;
  display_name: string | null;
  capacity: number | null;
}

export interface ReservationPaymentRef {
  transaction_reference: string;
  provider: string | null;
  payment_method: string;
  amount: string;
  currency: string;
  status: string;
  verified_at: string | null;
  created_at: string | null;
}

export interface ReservationEventRef {
  event_type: string;
  from_status: string | null;
  to_status: string | null;
  actor_type: string;
  actor_id: number | null;
  notes: string | null;
  created_at: string | null;
}

export interface ReservationDepositChangeRef {
  old_percentage: string;
  new_percentage: string;
  old_deposit_required: string;
  new_deposit_required: string;
  old_price_total: string;
  new_price_total: string;
  reason: string | null;
  actor_user_id: number;
  created_at: string | null;
}

export interface ReservationInvoiceSummary {
  id: number;
  document_number: string;
  status: string;
  currency: string;
  total: string;
  minimum_payment_percentage: string | null;
  minimum_payment_amount: string;
  minimum_payment_outstanding: string;
  paid_amount: string;
  outstanding_amount: string;
  payment_state: "unpaid" | "partially_paid" | "fully_paid";
  accepted_at: string | null;
  non_refundable_notice: string | null;
  can_accept: boolean;
  can_pay: boolean;
}

export interface ReservationInvoicePayment {
  transaction_reference: string;
  provider: string | null;
  payment_method: string;
  amount: string;
  currency: string;
  status: string;
  created_at: string | null;
  verified_at: string | null;
}

export interface ReservationInvoiceHistory {
  event: string;
  actor: { type: string; name: string | null; id?: number | null };
  timestamp: string | null;
  reference: string | null;
  amount: string | null;
  status: string | null;
  notes: string | null;
}

export interface ReservationInvoiceLine {
  id: number;
  description: string;
  detail: string | null;
  quantity: string;
  unit_of_measure: string;
  unit_price: string;
  line_total: string;
}

export interface ReservationInvoice extends ReservationInvoiceSummary {
  issue_date: string | null;
  expiry_date: string | null;
  subtotal: string;
  discount_amount: string;
  discount_description: string | null;
  tax_amount: string;
  notes: string | null;
  terms: string | null;
  accepted_revision: string | null;
  minimum_met: boolean;
  fully_paid: boolean;
  reservation: { id: number; reference: string; status: string; payment_status: string };
  lines: ReservationInvoiceLine[];
  payments: ReservationInvoicePayment[];
  history: ReservationInvoiceHistory[];
}

export interface ReservationRecord {
  id: number;
  reference: string;
  status: ReservationStatus;
  status_label: string;
  payment_status: string;
  payment_status_label: string;
  resource_mode: "table" | "seating_area" | "venue";
  category: { code: string | null; name: string | null; requires_approval: boolean };
  party_size: number;
  starts_at: string;
  ends_at: string;
  is_multi_day: boolean;
  contact: { name: string; phone: string; email: string | null };
  tables: ReservationTableRef[];
  seating_area: { id: number; name: string } | null;
  seating_areas: Array<{ id: number | null; name: string | null; capacity: number | null }>;
  special_requests: string | null;
  financials?: ReservationFinancials;
  financials_restricted?: boolean;
  price_breakdown?: Record<string, unknown> | null;
  hold_expires_at: string | null;
  quotation?: { document_number: string; status: string; total: string | null } | null;
  invoice?: ReservationInvoiceSummary | null;
  /** Absent for staff without reservation financial access. */
  financial_summary?: import("./services").ServiceFinancials;
  created_at: string | null;
  updated_at?: string | null;
  confirmed_at: string | null;
  can_pay_deposit: boolean;
  can_cancel: boolean;
  internal_notes?: string | null;
  decision_reason?: string | null;
  cancellation_reason?: string | null;
  customer_id?: number | null;
  events?: ReservationEventRef[];
  deposit_changes?: ReservationDepositChangeRef[];
  payments?: ReservationPaymentRef[];
  /** Phase 18: unified milestone timeline and the customer's next step. */
  timeline?: import("./tracking").TrackingTimelineEvent[];
  next_step?: string | null;
}

export interface ReservationPolicy {
  timezone: string;
  opening_hours: { open: string; close: string } | null;
  min_advance_minutes: number;
  max_days_ahead: number;
  min_duration_minutes: number;
  max_duration_minutes: number;
  hold_minutes: number;
  buffer_minutes: number;
  max_venue_days: number;
  cancellation_deadline_hours: number;
}

export interface ReservationCategoryConfig {
  code: "table" | "seating_area" | "whole_venue";
  name: string;
  description: string | null;
  pricing_mode: "per_guest" | "quote";
  price_per_guest: string | null;
  deposit_percentage: string;
  requires_approval: boolean;
  hold_minutes?: number;
  estimated_total?: string;
  estimated_deposit?: string;
}

export interface ReservationConfig {
  policy: ReservationPolicy;
  currency: string;
  categories: ReservationCategoryConfig[];
  areas: Array<{
    id: number;
    name: string;
    description: string | null;
    capacity: number;
    tables: Array<{ id: number; table_number: string; display_name: string; capacity: number }>;
  }>;
  tables: Array<{
    id: number;
    table_number: string;
    display_name: string;
    capacity: number;
    seating_area_id: number | null;
    seating_area: string | null;
  }>;
}

export interface AvailabilityResult {
  window: { starts_at: string; ends_at: string; days: number };
  party_size: number;
  policy: ReservationPolicy;
  venue: { available: boolean };
  areas: Array<{
    id: number;
    name: string;
    description: string | null;
    capacity: number;
    table_count: number;
    available_table_count: number;
    available: boolean;
  }>;
  tables: Array<{
    id: number;
    table_number: string;
    display_name: string;
    capacity: number;
    seating_area_id: number | null;
    seating_area: string | null;
    area_bookable: boolean;
    available: boolean;
  }>;
  suggestions: Array<{
    table_ids: number[];
    tables: AvailabilityResult["tables"];
    capacity: number;
  }>;
  categories: Record<string, ReservationCategoryConfig>;
}

export interface AdminReservationSettings {
  policy: ReservationPolicy;
  editable: string[];
  values: Record<string, number>;
}

export interface AdminReservationCategory {
  id: number;
  code: string;
  name: string;
  description: string | null;
  pricing_mode: "per_guest" | "quote";
  price_per_guest: string | null;
  deposit_percentage: string;
  requires_approval: boolean;
  hold_minutes: number | null;
  buffer_minutes: number | null;
  is_active: boolean;
  display_order: number;
}

export interface SeatingAreaRecord {
  id: number;
  name: string;
  description: string | null;
  capacity: number;
  is_bookable: boolean;
  is_active: boolean;
  display_order: number;
  tables_count: number;
  images: Array<{ id: number; url: string; display_order: number }>;
  primary_image_url: string | null;
  tables: Array<{
    id: number;
    table_number: string;
    display_name: string | null;
    capacity: number;
    booking_eligible: boolean;
    is_active: boolean;
  }>;
}
