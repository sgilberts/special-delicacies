import type { CateringRequestRecord, ReservationRecord } from "./store";

const STATUS_LABELS: Record<ReservationRecord["status"], string> = {
  pending: "Awaiting review",
  confirmed: "Confirmed",
  seated: "Seated",
  completed: "Completed",
  cancelled: "Cancelled",
};

const CANCELLABLE: ReservationRecord["status"][] = ["pending", "confirmed", "seated"];

/**
 * Shape a stored reservation the way the Laravel `ReservationPresenter` does.
 *
 * The public status page, the customer reservation list and the customer
 * reservation detail page all read the nested presenter fields (`category`,
 * `contact`, `tables`, `financials`). Serving the flat stored row crashes them.
 */
export function presentReservation(record: ReservationRecord) {
  const tables = record.table_numbers.map((number, index) => ({
    id: index + 1,
    table_number: number,
    display_name: `Table ${number}`,
    capacity: 4,
  }));
  const areas = record.seating_area_name
    ? [{ id: 1, name: record.seating_area_name, capacity: 40 }]
    : [];

  return {
    id: record.id,
    reference: record.reference,
    status: record.status,
    status_label: STATUS_LABELS[record.status],
    payment_status: "not_required",
    payment_status_label: "No deposit required",
    resource_mode: "table" as const,
    category: {
      code: record.category_code,
      name: record.category_name,
      requires_approval: record.status === "pending",
    },
    party_size: record.party_size,
    starts_at: record.starts_at,
    ends_at: record.ends_at,
    is_multi_day: new Date(record.starts_at).toDateString() !== new Date(record.ends_at).toDateString(),
    contact: {
      name: record.customer_name,
      phone: record.customer_phone,
      email: record.customer_email || null,
    },
    tables,
    seating_area: areas[0] ?? null,
    seating_areas: areas,
    special_requests: record.special_requests ?? null,
    financials: {
      currency: "GHS",
      price_total: "0.00",
      deposit_percentage: "0",
      deposit_required: "0.00",
      amount_paid: "0.00",
      deposit_outstanding: "0.00",
      balance: "0.00",
    },
    price_breakdown: null,
    hold_expires_at: null,
    quotation: null,
    invoice: null,
    created_at: record.created_at,
    updated_at: record.created_at,
    confirmed_at: record.status === "confirmed" ? record.created_at : null,
    can_pay_deposit: false,
    can_cancel: CANCELLABLE.includes(record.status),
  };
}

/**
 * Shape a stored catering enquiry the way the Laravel `CateringPresenter` does.
 *
 * The customer catering pages read `items`, `timeline` and `clarifications` as
 * arrays, so they must always be present even when the enquiry has none yet.
 */
export function presentCateringRequest(record: CateringRequestRecord) {
  return {
    reference: record.reference,
    request_type: "catering",
    status: record.status,
    event_name: record.event_type,
    event_type: record.event_type,
    event_date: record.event_date,
    service_time: null,
    guest_count: record.guest_count,
    venue_name: null,
    venue_address: record.venue_address,
    area: null,
    fulfilment_method: record.service_style,
    contact_name: record.contact_name,
    contact_phone: record.contact_phone,
    contact_email: record.contact_email,
    additional_info: record.notes ?? null,
    special_instructions: null,
    clarification_message: null,
    decline_reason: null,
    submitted_at: record.created_at,
    quoted_at: record.status === "quoted" ? record.created_at : null,
    approved_at: null,
    confirmed_at: null,
    completed_at: null,
    cancelled_at: null,
    customer: null,
    organisation: null,
    items: [],
    quotation: null,
    invoice: null,
    order: null,
    fulfilment: null,
    timeline: [],
    next_step: null,
    history: [],
    clarifications: [],
  };
}
