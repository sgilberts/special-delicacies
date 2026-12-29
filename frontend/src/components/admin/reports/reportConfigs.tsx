import { Link } from "react-router-dom";
import type { ReportColumn } from "@/components/admin/reports/DataTable";
import type { SummaryCard } from "@/components/admin/reports/SummaryCards";
import {
  asCurrencyRows,
  asNumber,
  asRecord,
  asString,
  formatCurrencyTotals,
  formatMoney,
  formatNumber,
  formatReportDate,
  humanStatus,
  statusTone,
  type ReportKey,
} from "@/lib/reports";

export type ReportFilter = { key: string; label: string; options: Array<{ value: string; label: string }> };

export type ReportConfig = {
  title: string;
  description: string;
  endpoint: string;
  errorMessage: string;
  emptyLabel: string;
  searchPlaceholder: string;
  columns: ReportColumn[];
  summary: (summary: Record<string, unknown>) => SummaryCard[];
  filters?: ReportFilter[];
};

const text = (row: Record<string, unknown>, key: string): string => {
  const value = row[key];

  return value === null || value === undefined || value === "" ? "—" : String(value);
};

const count = (row: Record<string, unknown>, key: string): string => formatNumber(asNumber(row[key]));

const money = (row: Record<string, unknown>, key: string): string => {
  const value = row[key];

  return value === null || value === undefined ? "—" : formatMoney(value as string, asString(row.currency) || "GHS");
};

const date = (row: Record<string, unknown>, key: string): string => formatReportDate(asString(row[key]) || null);

const StatusPill = ({ status }: { status: string }) => (
  <span className={`inline-block rounded-full px-2.5 py-1 text-xs font-bold ${statusTone(status)}`}>{humanStatus(status)}</span>
);

const statusCell = (row: Record<string, unknown>, key = "status") => <StatusPill status={asString(row[key])} />;

/** The record reference links straight to the module that owns it. */
const referenceCell = (row: Record<string, unknown>, key = "reference") => {
  const label = text(row, key);
  const link = asString(row.link);

  return link ? (
    <Link to={link} className="font-semibold text-[var(--color-accent)] underline-offset-2 hover:underline">
      {label}
    </Link>
  ) : (
    label
  );
};

const payerCell = (row: Record<string, unknown>) => text(row, "payer");

const statusOptions = (values: string[]) => values.map((value) => ({ value, label: humanStatus(value) }));

const CATERING_STATUSES = [
  "received", "under_review", "awaiting_clarification", "quotation_preparation", "quotation_issued",
  "awaiting_payment", "confirmed", "in_progress", "completed", "declined", "cancelled",
];

const PRODUCTION_STATUSES = [
  "queued", "accepted", "preparing", "preparation_completed", "quality_check", "ready_for_packaging",
  "packaged", "ready_for_collection", "ready_for_dispatch", "completed", "cancelled",
];

const DISPATCH_STATUSES = ["awaiting_dispatch", "assigned", "collected_by_driver", "in_transit", "delivered", "failed"];

const programmeColumns = (): ReportColumn[] => [
  { key: "reference", label: "Programme", sortType: "reference", render: (row) => referenceCell(row) },
  { key: "status", label: "Status", sortType: "status", render: (row) => statusCell(row) },
  { key: "days_in_period", label: "Service days", align: "right", sortType: "number", render: (row) => count(row, "days_in_period") },
  { key: "meal_quantity", label: "Meals", align: "right", sortType: "number", render: (row) => count(row, "meal_quantity") },
  {
    key: "deliveries",
    label: "Deliveries",
    align: "right",
    sortType: "number",
    render: (row) => `${count(row, "deliveries_completed")} / ${count(row, "deliveries_scheduled")}`,
  },
  { key: "total", label: "Order value", align: "right", sortType: "currency", render: (row) => money(row, "total") },
];

const programmeSummary = (summary: Record<string, unknown>): SummaryCard[] => [
  {
    label: "Programmes in period",
    value: formatNumber(asNumber(summary.programmes)),
    hint: `${formatNumber(asNumber(summary.active))} active · ${formatNumber(asNumber(summary.awaiting_approval))} awaiting approval`,
  },
  { label: "Service days", value: formatNumber(asNumber(summary.service_days)) },
  { label: "Meal quantity", value: formatNumber(asNumber(summary.meal_quantity)) },
  {
    label: "Deliveries scheduled",
    value: formatNumber(asNumber(summary.deliveries_scheduled)),
    hint: `${formatNumber(asNumber(summary.deliveries_completed))} completed · ${formatNumber(asNumber(summary.deliveries_failed))} failed`,
  },
];

export const REPORT_CONFIGS: Record<Exclude<ReportKey, "overview" | "exceptions">, ReportConfig> = {
  catering: {
    title: "Event catering",
    description: "Requests received, quotations issued and the commercial documents linked to them. A quotation is not an invoice.",
    endpoint: "/admin/reports/catering",
    errorMessage: "Catering reporting could not be loaded.",
    emptyLabel: "No catering requests were created in this period.",
    searchPlaceholder: "Search reference, event or contact",
    filters: [{ key: "status", label: "Status", options: statusOptions(CATERING_STATUSES) }],
    summary: (summary) => [
      {
        label: "Requests received",
        value: formatNumber(asNumber(summary.requests)),
        hint: `${formatNumber(asNumber(summary.awaiting_restaurant_action))} awaiting restaurant action`,
        definition: "Catering requests created in the period.",
      },
      {
        label: "Awaiting customer response",
        value: formatNumber(asNumber(summary.awaiting_customer_response)),
        hint: "Quotation issued to the customer",
      },
      {
        label: "Quoted value",
        value: formatCurrencyTotals(asCurrencyRows(summary.quoted_value)),
        hint: "Quotations linked to requests in the period",
      },
      {
        label: "Accepted value",
        value: formatCurrencyTotals(asCurrencyRows(summary.accepted_value)),
        hint: `${formatNumber(asNumber(summary.quotations_declined))} declined`,
      },
    ],
    columns: [
      { key: "reference", label: "Request", sortType: "reference", render: (row) => referenceCell(row) },
      { key: "event_name", label: "Event", sortType: "text", render: (row) => text(row, "event_name") },
      { key: "status", label: "Status", sortType: "status", render: (row) => statusCell(row) },
      { key: "event_date", label: "Event date", sortType: "date", render: (row) => date(row, "event_date") },
      { key: "guest_count", label: "Guests", align: "right", sortType: "number", render: (row) => count(row, "guest_count") },
      {
        key: "quotation",
        label: "Quotation",
        sortType: "reference",
        render: (row) => (
          <span>
            {text(row, "quotation_number")}
            {row.quotation_total ? <span className="ml-2 font-semibold">{money(row, "quotation_total")}</span> : null}
          </span>
        ),
      },
      { key: "created_at", label: "Requested", sortType: "date", render: (row) => date(row, "created_at") },
    ],
  },

  corporate: {
    title: "Corporate meal programmes",
    description: "Recurring corporate programmes, their scheduled service days and the deliveries generated for them.",
    endpoint: "/admin/reports/corporate",
    errorMessage: "Corporate programme reporting could not be loaded.",
    emptyLabel: "No corporate programmes fall inside this period.",
    searchPlaceholder: "Search programme reference or contact",
    filters: [{ key: "status", label: "Status", options: statusOptions(["pending_approval", "approved", "rejected", "cancelled"]) }],
    summary: programmeSummary,
    columns: programmeColumns(),
  },

  school: {
    title: "School meal programmes",
    description: "School programmes reported as aggregated meal quantities only. No student identity or dietary detail is included.",
    endpoint: "/admin/reports/school",
    errorMessage: "School programme reporting could not be loaded.",
    emptyLabel: "No school programmes fall inside this period.",
    searchPlaceholder: "Search programme reference or contact",
    filters: [{ key: "status", label: "Status", options: statusOptions(["pending_approval", "approved", "rejected", "cancelled"]) }],
    summary: (summary) => [
      ...programmeSummary(summary),
      {
        label: "Special dietary meals",
        value: formatNumber(asNumber(summary.special_quantity)),
        hint: "Aggregated only — no student is identified",
      },
    ],
    columns: programmeColumns(),
  },

  production: {
    title: "Production and fulfilment",
    description: "Production jobs scheduled in the period, their planned quantities and kitchen exceptions.",
    endpoint: "/admin/reports/production",
    errorMessage: "Production reporting could not be loaded.",
    emptyLabel: "No production jobs are scheduled in this period.",
    searchPlaceholder: "Search job or source reference",
    filters: [
      { key: "status", label: "Status", options: statusOptions(PRODUCTION_STATUSES) },
      {
        key: "source_type",
        label: "Source",
        options: [
          { value: "order", label: "Restaurant order" },
          { value: "catering", label: "Catering" },
          { value: "corporate", label: "Corporate" },
          { value: "school", label: "School" },
        ],
      },
    ],
    summary: (summary) => [
      {
        label: "Production jobs",
        value: formatNumber(asNumber(summary.jobs)),
        hint: `${formatNumber(asNumber(summary.incomplete_jobs))} still open`,
      },
      { label: "Planned quantity", value: formatNumber(asNumber(summary.planned_quantity)) },
      { label: "Completed quantity", value: formatNumber(asNumber(summary.completed_quantity)) },
      {
        label: "Quality exceptions",
        value: formatNumber(asNumber(summary.quality_exceptions)),
        hint: `${formatNumber(asNumber(summary.packaged_jobs))} packaged`,
      },
    ],
    columns: [
      { key: "reference", label: "Job", sortType: "reference", render: (row) => referenceCell(row) },
      { key: "source_label", label: "Source", render: (row) => text(row, "source_label") },
      { key: "status", label: "Status", sortType: "status", render: (row) => statusCell(row) },
      { key: "fulfilment_date", label: "Fulfilment", sortType: "date", render: (row) => date(row, "fulfilment_date") },
      { key: "planned_quantity", label: "Planned", align: "right", sortType: "number", render: (row) => count(row, "planned_quantity") },
      { key: "dispatch_status", label: "Dispatch", sortType: "status", render: (row) => statusCell(row, "dispatch_status") },
      { key: "requires_review", label: "Review", sortType: "status", render: (row) => (row.requires_review ? "Flagged" : "—") },
    ],
  },

  delivery: {
    title: "Delivery performance",
    description: "Delivery jobs by dispatch state. Timing is only measured where both timestamps exist; no on-time target is assumed.",
    endpoint: "/admin/reports/delivery",
    errorMessage: "Delivery reporting could not be loaded.",
    emptyLabel: "No deliveries are scheduled in this period.",
    searchPlaceholder: "Search delivery or source reference",
    filters: [{ key: "dispatch_status", label: "Dispatch", options: statusOptions(DISPATCH_STATUSES) }],
    summary: (summary) => {
      const timing = asRecord(summary.timing);

      return [
        { label: "Deliveries scheduled", value: formatNumber(asNumber(summary.scheduled)) },
        { label: "Completed", value: formatNumber(asNumber(summary.completed)) },
        {
          label: "Failed",
          value: formatNumber(asNumber(summary.failed)),
          hint: `${formatNumber(asNumber(summary.pending))} still pending`,
        },
        {
          label: "Measurable timing",
          value: formatNumber(asNumber(timing.measurable)),
          hint: `${formatNumber(asNumber(timing.completed_on_or_before_required))} completed on or before the committed time`,
          definition: asString(timing.note),
        },
      ];
    },
    columns: [
      { key: "reference", label: "Delivery", sortType: "reference", render: (row) => referenceCell(row) },
      { key: "source_label", label: "Source", render: (row) => text(row, "source_label") },
      { key: "dispatch_status", label: "Dispatch", sortType: "status", render: (row) => statusCell(row, "dispatch_status") },
      { key: "fulfilment_date", label: "Fulfilment", sortType: "date", render: (row) => date(row, "fulfilment_date") },
      { key: "location_label", label: "Location", sortType: "text", render: (row) => text(row, "location_label") },
      { key: "delivery_completed_at", label: "Delivered", sortType: "date", render: (row) => date(row, "delivery_completed_at") },
    ],
  },

  reservations: {
    title: "Reservations and venue",
    description: "Bookings that start inside the period. Venue utilisation is not calculated because no bookable capacity or operating period is configured.",
    endpoint: "/admin/reports/reservations",
    errorMessage: "Reservation reporting could not be loaded.",
    emptyLabel: "No reservations start in this period.",
    searchPlaceholder: "Search reference or contact",
    filters: [
      {
        key: "status",
        label: "Status",
        options: statusOptions(["pending", "awaiting_payment", "confirmed", "declined", "cancelled", "expired", "completed"]),
      },
      {
        key: "resource_mode",
        label: "Booking type",
        options: [
          { value: "table", label: "Table" },
          { value: "seating_area", label: "Seating area" },
          { value: "venue", label: "Whole venue" },
        ],
      },
    ],
    summary: (summary) => [
      { label: "Bookings", value: formatNumber(asNumber(summary.bookings)) },
      { label: "Guests", value: formatNumber(asNumber(summary.guests)), hint: `${formatNumber(asNumber(summary.multi_day))} multi-day` },
      {
        label: "Confirmed",
        value: formatNumber(asNumber(summary.confirmed)),
        hint: `${formatNumber(asNumber(summary.pending))} awaiting action`,
      },
      {
        label: "Venue utilisation",
        value: "Not calculated",
        hint: asString(asRecord(summary.utilisation).reason) || "No bookable capacity configured",
      },
    ],
    columns: [
      { key: "reference", label: "Reservation", sortType: "reference", render: (row) => referenceCell(row) },
      { key: "status", label: "Status", sortType: "status", render: (row) => statusCell(row) },
      { key: "resource_mode", label: "Booking type", sortType: "text", render: (row) => humanStatus(asString(row.resource_mode)) },
      { key: "party_size", label: "Guests", align: "right", sortType: "number", render: (row) => count(row, "party_size") },
      { key: "starts_at", label: "Starts", sortType: "date", render: (row) => date(row, "starts_at") },
      { key: "payment_status", label: "Payment", sortType: "status", render: (row) => humanStatus(asString(row.payment_status)) },
      { key: "price_total", label: "Price", align: "right", sortType: "currency", financial: true, render: (row) => money(row, "price_total") },
    ],
  },

  quotations: {
    title: "Quotations awaiting response",
    description: "Issued quotations the customer has not yet answered. No response deadline exists, so nothing is marked overdue.",
    endpoint: "/admin/reports/quotations",
    errorMessage: "Quotation reporting could not be loaded.",
    emptyLabel: "No quotations were issued in this period.",
    searchPlaceholder: "Search quotation or customer",
    filters: [
      {
        key: "status",
        label: "Status",
        options: statusOptions(["issued", "accepted", "declined", "expired", "cancelled"]),
      },
    ],
    summary: (summary) => [
      { label: "Quotations", value: formatNumber(asNumber(summary.quotations)) },
      { label: "Quoted value", value: formatCurrencyTotals(asCurrencyRows(summary.value)), hint: "Not an invoice and not a receipt" },
    ],
    columns: [
      { key: "document_number", label: "Quotation", sortType: "reference", render: (row) => referenceCell(row, "document_number") },
      { key: "payer", label: "Customer", sortType: "text", render: payerCell },
      { key: "issue_date", label: "Issued", sortType: "date", render: (row) => date(row, "issue_date") },
      { key: "status", label: "Status", sortType: "status", render: (row) => statusCell(row) },
      { key: "days_since_issued", label: "Days since issue", align: "right", render: (row) => count(row, "days_since_issued") },
      { key: "total", label: "Value", align: "right", sortType: "currency", render: (row) => money(row, "total") },
    ],
  },

  receivables: {
    title: "Invoices and receivables",
    description: "Issued invoices with their active allocations, applied credit and outstanding balance.",
    endpoint: "/admin/reports/receivables",
    errorMessage: "Receivable reporting could not be loaded.",
    emptyLabel: "No invoices with an outstanding balance were issued in this period.",
    searchPlaceholder: "Search invoice or customer",
    filters: [
      {
        key: "only_outstanding",
        label: "Show",
        options: [
          { value: "true", label: "Outstanding only" },
          { value: "false", label: "All invoices" },
        ],
      },
    ],
    summary: (summary) => [
      { label: "Invoices", value: formatNumber(asNumber(summary.invoices)) },
      { label: "Invoice value", value: formatCurrencyTotals(asCurrencyRows(summary.invoice_value)) },
      {
        label: "Active allocations",
        value: formatCurrencyTotals(asCurrencyRows(summary.allocated)),
        hint: "Reversed allocations excluded",
      },
      { label: "Outstanding", value: formatCurrencyTotals(asCurrencyRows(summary.outstanding)) },
    ],
    columns: [
      { key: "document_number", label: "Invoice", sortType: "reference", render: (row) => referenceCell(row, "document_number") },
      { key: "payer", label: "Customer", sortType: "text", render: payerCell },
      { key: "issue_date", label: "Issued", sortType: "date", render: (row) => date(row, "issue_date") },
      { key: "due_date", label: "Due", sortType: "date", render: (row) => date(row, "due_date") },
      { key: "total", label: "Invoice value", align: "right", sortType: "currency", render: (row) => money(row, "total") },
      { key: "outstanding_balance", label: "Outstanding", align: "right", sortType: "currency", render: (row) => money(row, "outstanding_balance") },
      { key: "payment_state", label: "Payment state", sortType: "status", render: (row) => statusCell(row, "payment_state") },
    ],
  },

  payments: {
    title: "Payments and allocations",
    description: "Verified receipts, pending and failed transactions, active and reversed allocations and unallocated receipts.",
    endpoint: "/admin/reports/payments",
    errorMessage: "Payment reporting could not be loaded.",
    emptyLabel: "No payment transactions were reported in this period.",
    searchPlaceholder: "Search reference or payer",
    filters: [
      { key: "status", label: "Status", options: statusOptions(["pending", "succeeded", "failed", "cancelled", "refunded"]) },
      {
        key: "payment_method",
        label: "Method",
        options: [
          { value: "cash", label: "Cash" },
          { value: "gateway", label: "Online" },
        ],
      },
    ],
    summary: (summary) => [
      { label: "Transactions", value: formatNumber(asNumber(summary.transactions)) },
      { label: "Verified receipts", value: formatCurrencyTotals(asCurrencyRows(summary.verified_receipts)) },
      {
        label: "Unallocated receipts",
        value: formatCurrencyTotals(asCurrencyRows(summary.unallocated)),
        hint: "Not an invoice payment",
      },
      { label: "Reversed allocations", value: formatCurrencyTotals(asCurrencyRows(summary.reversed_allocated)) },
    ],
    columns: [
      { key: "transaction_reference", label: "Transaction", sortType: "reference", render: (row) => referenceCell(row, "transaction_reference") },
      { key: "payer", label: "Payer", sortType: "text", render: payerCell },
      { key: "payment_method", label: "Method", sortType: "text", render: (row) => humanStatus(asString(row.payment_method)) },
      { key: "amount", label: "Amount", align: "right", sortType: "currency", render: (row) => money(row, "amount") },
      { key: "status", label: "Status", sortType: "status", render: (row) => statusCell(row) },
      { key: "active_allocated_amount", label: "Active allocated", align: "right", sortType: "currency", render: (row) => money(row, "active_allocated_amount") },
      { key: "unallocated_amount", label: "Unallocated", align: "right", sortType: "currency", render: (row) => money(row, "unallocated_amount") },
    ],
  },

  refunds: {
    title: "Refunds and adjustments",
    description: "Requested, approved, submitted, confirmed, failed and rejected refunds stay distinct. Credit notes are adjustments, not cash refunds.",
    endpoint: "/admin/reports/refunds",
    errorMessage: "Refund reporting could not be loaded.",
    emptyLabel: "No refunds were requested in this period.",
    searchPlaceholder: "Search refund or payment reference",
    filters: [
      {
        key: "status",
        label: "Status",
        options: statusOptions(["requested", "approved", "submitting", "submitted", "confirmed", "failed", "rejected"]),
      },
    ],
    summary: (summary) => {
      const creditNotes = asRecord(summary.credit_notes);

      return [
        {
          label: "Refunds requested",
          value: formatNumber(asNumber(summary.refunds)),
          hint: `${formatNumber(asNumber(summary.approved))} approved · ${formatNumber(asNumber(summary.submitted))} submitted`,
        },
        { label: "Confirmed", value: formatNumber(asNumber(summary.confirmed)), hint: `${formatNumber(asNumber(summary.failed))} failed` },
        { label: "Requested value", value: formatCurrencyTotals(asCurrencyRows(summary.amounts_by_status)) },
        {
          label: "Credit notes issued",
          value: formatCurrencyTotals(asCurrencyRows(creditNotes.value)),
          hint: `${formatNumber(asNumber(creditNotes.issued))} in period · an adjustment, not a refund`,
        },
      ];
    },
    columns: [
      { key: "refund_reference", label: "Refund", sortType: "reference", render: (row) => referenceCell(row, "refund_reference") },
      { key: "payer", label: "Payer", sortType: "text", render: payerCell },
      { key: "amount", label: "Amount", align: "right", sortType: "currency", render: (row) => money(row, "amount") },
      { key: "status", label: "Status", sortType: "status", render: (row) => statusCell(row) },
      { key: "requested_at", label: "Requested", sortType: "date", render: (row) => date(row, "requested_at") },
      { key: "confirmed_at", label: "Confirmed", sortType: "date", render: (row) => date(row, "confirmed_at") },
    ],
  },

  customers: {
    title: "Customer activity",
    description: "New accounts and the records customers are attached to. Guest orders are counted but never attributed to a customer.",
    endpoint: "/admin/reports/customers",
    errorMessage: "Customer activity reporting could not be loaded.",
    emptyLabel: "No customer activity in this period.",
    searchPlaceholder: "Search customer name or contact",
    filters: [
      {
        key: "new_only",
        label: "Show",
        options: [
          { value: "true", label: "New accounts only" },
          { value: "false", label: "All activity" },
        ],
      },
    ],
    summary: (summary) => [
      { label: "New customers", value: formatNumber(asNumber(summary.new_customers)) },
      { label: "Active customers", value: formatNumber(asNumber(summary.active_customers)) },
      { label: "Orders placed", value: formatNumber(asNumber(summary.orders_placed)), hint: "Includes guest orders" },
      { label: "Catering requests", value: formatNumber(asNumber(summary.catering_requests)) },
    ],
    columns: [
      { key: "name", label: "Customer", sortType: "text", render: (row) => referenceCell(row, "name") },
      { key: "email", label: "Email", sortType: "text", render: (row) => text(row, "email") },
      { key: "phone", label: "Phone", sortType: "text", render: (row) => text(row, "phone") },
      { key: "catering_requests", label: "Catering", align: "right", sortType: "number", render: (row) => count(row, "catering_requests") },
      { key: "reservations", label: "Reservations", align: "right", sortType: "number", render: (row) => count(row, "reservations") },
      { key: "documents", label: "Documents", align: "right", sortType: "number", render: (row) => count(row, "documents") },
      { key: "created_at", label: "Customer since", sortType: "date", render: (row) => date(row, "created_at") },
    ],
  },
};
