// Phase 21 — shared types and formatting helpers for inventory, procurement
// and the supplier directory. Everything here is presentation only; quantities
// and amounts arrive from the API as decimal strings.

export interface PageMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface Paged<T> {
  data: T[];
  meta: PageMeta;
}

export interface StockUnit {
  id: number;
  code: string;
  name: string;
  dimension: string;
  factor_to_base: string | null;
  is_active: boolean;
}

export interface StockCategory {
  id: number;
  slug: string;
  name: string;
  description: string | null;
  is_active: boolean;
  items_count: number;
}

export interface StockLocation {
  id: number;
  code: string;
  name: string;
  description: string | null;
  is_active: boolean;
  balances_count: number;
  movements_count: number;
}

export interface StockItemSummary {
  id: number;
  sku: string;
  name: string;
  category_id: number;
  category: string | null;
  base_unit_id: number;
  base_unit: string | null;
  tracks_batches: boolean;
  tracks_expiry: boolean;
  minimum_stock_quantity: string | null;
  is_active: boolean;
  movements_count: number | null;
  locations: { stock_location_id: number; name: string | null; minimum_stock_quantity: string | null; is_active: boolean }[];
}

export interface StockItemSelection {
  id: number;
  sku: string;
  name: string;
  base_unit: string | null;
  category: string | null;
  tracks_batches: boolean;
  tracks_expiry: boolean;
}

export interface StockMovementRow {
  id: number;
  reference: string;
  item: { id: number; sku: string; name: string } | null;
  location: string | null;
  batch: string | null;
  movement_type: string;
  movement_label: string;
  direction: string;
  quantity: string;
  base_quantity: string;
  unit: string | null;
  source_reference: string | null;
  reason: string | null;
  actor: string | null;
  occurred_at: string | null;
}

export interface StockBatchRow {
  id: number;
  batch_reference: string;
  item: { id: number; sku: string; name: string } | null;
  location: string | null;
  received_quantity: string;
  remaining_quantity: string;
  received_at: string | null;
  expiry_date: string | null;
  status: "expired" | "expiring" | "valid";
}

export interface OnHandRow {
  item_id: number;
  sku: string;
  item: string;
  category: string;
  location_id: number;
  location: string;
  unit: string;
  quantity: string;
  minimum: string | null;
  low_stock: boolean;
  last_movement_at: string | null;
}

export interface StockCountRow {
  id: number;
  reference: string;
  location: string | null;
  status: string;
  snapshot_at: string | null;
  lines_count: number;
  counter: string | null;
  reviewer: string | null;
  reviewed_at: string | null;
  review_notes: string | null;
}

export interface StockCountLine {
  id: number;
  item_id: number;
  item: string | null;
  sku: string | null;
  batch: string | null;
  batch_id: number | null;
  expiry_date: string | null;
  unit: string | null;
  system_quantity: string;
  physical_quantity: string | null;
  variance: string | null;
  notes: string | null;
  counted_at: string | null;
}

export interface StockCountDetail extends StockCountRow {
  scope_notes: string | null;
  created_by: string | null;
  submitted_by: string | null;
  lines: StockCountLine[];
  intervening_movements: { reference: string; item_id: number; movement_type: string; quantity: string; created_at: string | null }[];
}

export interface SupplierRow {
  id: number;
  code: string;
  name: string;
  contact_person: string | null;
  email: string | null;
  phone: string | null;
  is_active: boolean;
  categories: { id: number; name: string }[];
}

export interface SupplierDetail extends SupplierRow {
  address: string | null;
  notes: string | null;
  created_at: string | null;
  activity: {
    purchase_orders: number;
    completed_receipts: number;
    partial_receipts: number;
    rejected_or_damaged_lines: number;
    last_delivery_date: string | null;
    recorded_invoice_count: number;
    recorded_invoice_amount: string;
  };
  recent_purchase_orders: { reference: string; status: string; status_label: string; total_amount: string; currency: string; lines_count: number; created_at: string | null }[];
  recent_receipts: { reference: string; received_at: string | null; purchase_order_id: number }[];
  recent_invoices: { reference: string; invoice_number: string; invoice_date: string | null; due_date: string | null; amount: string; currency: string }[];
}

export interface RequisitionLine {
  id?: number;
  stock_item_id: number;
  item?: string | null;
  sku?: string | null;
  quantity: string;
  unit_id: number;
  unit?: string | null;
  preferred_supplier_id: number | null;
  preferred_supplier?: string | null;
  notes: string | null;
}

export interface RequisitionRow {
  id: number;
  reference: string;
  status: string;
  reason: string;
  required_date: string | null;
  notes: string | null;
  location: string | null;
  requesting_location_id: number | null;
  requester: string | null;
  requested_by: number | null;
  reviewer: string | null;
  reviewed_at: string | null;
  review_notes: string | null;
  submitted_at: string | null;
  created_at: string | null;
  lines_count: number;
  lines: RequisitionLine[];
  events?: { action: string; actor: string | null; notes: string | null; at: string | null }[];
}

export interface PurchaseOrderLine {
  id?: number;
  stock_item_id: number;
  item?: string | null;
  sku?: string | null;
  quantity: string;
  received_quantity?: string;
  remaining_quantity?: string;
  unit_id: number;
  unit?: string | null;
  unit_price: string;
  line_total?: string;
  notes: string | null;
}

export interface PurchaseOrderRow {
  id: number;
  reference: string;
  status: string;
  status_label: string;
  supplier_id: number;
  supplier: string | null;
  currency: string;
  total_amount: string;
  expected_delivery_date: string | null;
  created_at: string | null;
  approved_at: string | null;
  approved_by: string | null;
  creator: string | null;
  receipts_count: number | null;
  lines_count: number;
  ordered_quantity: string;
  received_quantity: string;
  remaining_quantity: string;
  replaces_purchase_order_id: number | null;
  can_receive: boolean;
  lines: PurchaseOrderLine[];
}

export interface PurchaseOrderDetail extends PurchaseOrderRow {
  supplier_detail: { id: number; name: string; code: string; contact_person: string | null; email: string | null; phone: string | null } | null;
  requisition_reference: string | null;
  notes: string | null;
  cancellation_reason: string | null;
  receipts: {
    id: number;
    reference: string;
    received_by: string | null;
    received_at: string | null;
    notes: string | null;
    lines: {
      item: string | null;
      sku: string | null;
      delivered_quantity: string;
      accepted_quantity: string;
      rejected_quantity: string;
      damaged_quantity: string;
      unit: string | null;
      batch_reference: string | null;
      expiry_date: string | null;
      rejection_reason: string | null;
    }[];
  }[];
  invoices: { reference: string; invoice_number: string; invoice_date: string | null; due_date: string | null; amount: string; currency: string }[];
}

export interface SupplierInvoiceRow {
  id: number;
  reference: string;
  supplier: string | null;
  invoice_number: string;
  invoice_date: string | null;
  due_date: string | null;
  currency: string;
  amount: string;
  purchase_order: string | null;
  goods_receipt: string | null;
  document_reference: string | null;
  recorded_by: string | null;
  recorded_at: string | null;
  status: string;
}

export interface GoodsReceiptRow {
  id: number;
  reference: string;
  purchase_order: string | null;
  supplier: string | null;
  received_by: string | null;
  received_at: string | null;
  notes: string | null;
  lines: {
    item: string | null;
    sku: string | null;
    delivered_quantity: string;
    accepted_quantity: string;
    rejected_quantity: string;
    damaged_quantity: string;
    unit: string | null;
    batch_reference: string | null;
    expiry_date: string | null;
    rejection_reason: string | null;
  }[];
}

export interface InventorySummary {
  active_items: number;
  active_locations: number;
  low_stock_items: number;
  expiring_batches: number;
  expired_batches: number;
  pending_counts: number;
  movements_today: number;
}

export const MOVEMENT_TYPE_OPTIONS = [
  { value: "", label: "All movements" },
  { value: "opening_balance", label: "Opening balance" },
  { value: "manual_issue", label: "Manual issue" },
  { value: "adjustment_increase", label: "Adjustment increase" },
  { value: "adjustment_decrease", label: "Adjustment decrease" },
  { value: "wastage", label: "Wastage" },
  { value: "spoilage", label: "Spoilage" },
  { value: "transfer_out", label: "Transfer out" },
  { value: "transfer_in", label: "Transfer in" },
  { value: "goods_receipt", label: "Goods receipt" },
  { value: "stock_count", label: "Stock count reconciliation" },
];

export const REQUISITION_STATUSES = ["draft", "submitted", "approved", "rejected", "cancelled"] as const;
export const PURCHASE_ORDER_STATUSES = ["draft", "submitted", "approved", "partially_received", "fully_received", "cancelled"] as const;
export const STOCK_COUNT_STATUSES = ["counting", "submitted", "approved", "rejected"] as const;

export function apiMessage(error: unknown, fallback: string): string {
  const response = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response;
  const errors = response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0];
    if (first?.length) return first[0];
  }
  return response?.data?.message ?? fallback;
}

export function formatQuantity(value: string | number | null | undefined, unit?: string | null): string {
  if (value === null || value === undefined || value === "") return "—";
  const numeric = Number(value);
  const formatted = Number.isFinite(numeric)
    ? numeric.toLocaleString(undefined, { maximumFractionDigits: 3 })
    : String(value);
  return unit ? `${formatted} ${unit}` : formatted;
}

export function formatMoney(value: string | number | null | undefined, currency = "GHS"): string {
  if (value === null || value === undefined || value === "") return "—";
  const numeric = Number(value);
  if (!Number.isFinite(numeric)) return String(value);
  return `${currency} ${numeric.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export function formatDate(value: string | null | undefined): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "numeric" });
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return "—";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return value;
  return date.toLocaleString(undefined, { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
}

export function humanize(value: string | null | undefined): string {
  if (!value) return "—";
  return value
    .replace(/_/g, " ")
    .replace(/\b\w/g, (character) => character.toUpperCase());
}

export type Tone = "neutral" | "success" | "warning" | "danger" | "info";

export function statusTone(status: string | null | undefined): Tone {
  switch (status) {
    case "approved":
    case "fully_received":
    case "valid":
    case "active":
      return "success";
    case "submitted":
    case "partially_received":
    case "expiring":
    case "counting":
      return "warning";
    case "rejected":
    case "cancelled":
    case "expired":
    case "decrease":
      return "danger";
    case "draft":
      return "neutral";
    default:
      return "info";
  }
}

export function directionTone(direction: string | null | undefined): Tone {
  return direction === "in" ? "success" : "danger";
}

/** Ledger movements use the API's in/out direction, never a signed number. */
export function directionSign(direction: string | null | undefined): string {
  return direction === "in" ? "+" : "−";
}
