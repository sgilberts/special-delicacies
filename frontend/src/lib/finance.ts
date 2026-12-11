import api from "@/lib/api";
import { getApiBaseUrl } from "@/lib/apiBaseUrl";

/**
 * Phase 25 — financial management API client.
 *
 * Financial figures are always rendered from the backend response. Nothing here
 * recalculates a balance, applies a rate or derives an outstanding amount.
 */

export interface FinanceMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface FinancialCategory {
  id: number;
  category_type: "income" | "expense";
  code: string;
  name: string;
  description: string | null;
  is_active: boolean;
  is_system: boolean;
  event_count: number | null;
  created_at: string;
  updated_at: string;
}

export interface CostCentre {
  id: number;
  code: string;
  name: string;
  description: string | null;
  is_active: boolean;
  event_count: number | null;
  created_at: string;
  updated_at: string;
}

export interface AgeingBucket {
  key: string;
  label: string;
  amount: string;
}

export interface ReceivablesCurrency {
  currency: string;
  outstanding: string;
  buckets: AgeingBucket[];
}

export interface ReceivablesSummary {
  as_of: string;
  timezone: string;
  currencies: ReceivablesCurrency[];
  counts: {
    invoices: number;
    open_invoices: number;
    overdue_invoices: number;
    unpaid_invoices: number;
    partially_paid_invoices: number;
    fully_paid_invoices: number;
  };
  definitions: Record<string, string>;
}

export interface ReceivableInvoice {
  id: number;
  document_number: string;
  payer: string;
  payer_type: "customer" | "organisation";
  issue_date: string | null;
  due_date: string | null;
  days_overdue: number | null;
  ageing_bucket: string;
  currency: string;
  invoice_total: string;
  allocated_amount: string;
  credit_applied_amount: string;
  outstanding_balance: string;
  payment_state: string;
  as_of: string;
}

export interface ReceivableDetail {
  invoice: {
    id: number;
    document_number: string;
    customer: string | null;
    organisation: string | null;
    issue_date: string | null;
    due_date: string | null;
    currency: string;
    total: string;
    status: string;
  };
  balance: {
    invoice_total: string;
    allocated_amount: string;
    credit_applied_amount: string;
    settled_amount: string;
    outstanding_balance: string;
    payment_state: string;
  };
  allocations: {
    id: number;
    amount: string;
    currency: string;
    allocated_at: string;
    operation_reference: string | null;
    allocated_by: string | null;
    reversed: boolean;
    reversed_at: string | null;
    reversal_reason: string | null;
  }[];
  credit_entries: { id: number; entry_type: string; amount: string; currency: string; reason: string | null; created_at: string }[];
  credit_notes: { id: number; document_number: string; status: string; issue_date: string | null; total: string; currency: string }[];
}

export interface PayablesCurrency {
  currency: string;
  recorded_total: string;
  invoice_count: number;
  due_passed_total: string;
  due_passed_count: number;
}

export interface PayablesSummary {
  as_of: string;
  currencies: PayablesCurrency[];
  suppliers: number;
  policy: Record<string, string>;
  definitions: Record<string, string>;
}

export interface SupplierInvoiceRow {
  id: number;
  reference: string;
  invoice_number: string;
  supplier: string;
  invoice_date: string | null;
  due_date: string | null;
  due_passed: boolean;
  currency: string;
  amount: string;
  purchase_order_reference: string | null;
  goods_receipt_reference: string | null;
  settlement: string;
  as_of: string;
}

export interface SupplierTotalRow {
  supplier_id: number;
  supplier: string;
  currency: string;
  invoice_count: number;
  recorded_total: string;
  due_passed_total: string;
  latest_invoice_date: string | null;
  payments_recorded: string;
  outstanding: string | null;
}

export interface CreditLimit {
  id: number;
  payer_type: "customer" | "organisation";
  payer: string | null;
  customer_id: number | null;
  organisation_id: number | null;
  currency: string;
  status: "pending" | "approved" | "rejected" | "suspended" | "removed";
  limit_amount: string;
  exposure: string;
  available_credit: string | null;
  effective_date: string | null;
  expiry_date: string | null;
  reason: string | null;
  proposed_by: string | null;
  proposed_at: string;
  decided_by: string | null;
  decided_at: string | null;
  decision_reason: string | null;
  enforcement: { enabled: boolean; policy: string };
}

export interface CreditLimitEvent {
  id: number;
  action: string;
  from_status: string | null;
  to_status: string | null;
  limit_amount: string | null;
  reason: string | null;
  user: string | null;
  created_at: string;
}

export interface OperationalSummary {
  period: { from: string; to: string; timezone: string };
  receipts: {
    by_currency: { currency: string; amount: string; receipt_count: number }[];
    by_payment_method: { currency: string; payment_method: string; amount: string }[];
    gateway_verified: { currency: string; provider: string; amount: string; receipt_count: number; settlement: null }[];
    provider_settlement: { available: boolean; reason: string; decision: string };
  };
  refunds: { lifecycle: Record<string, { currency: string; amount: string; refund_count: number }[]>; note: string };
  credit_notes: { issued: { currency: string; amount: string; note_count: number }[]; note: string };
  tax: { by_currency: { currency: string; tax_amount: string; document_total: string }[]; rates_observed: string[]; note: string };
  receivables: ReceivablesSummary;
  payables: PayablesSummary;
  not_available: { section: string; decision: string; reason: string }[];
  definitions: Record<string, string>;
}

export const financeApi = {
  categories: {
    list: (params: Record<string, unknown>) => api.get("/admin/financials/categories", { params }),
    create: (payload: Record<string, unknown>) => api.post("/admin/financials/categories", payload),
    update: (id: number, payload: Record<string, unknown>) => api.patch(`/admin/financials/categories/${id}`, payload),
    setActive: (id: number, payload: Record<string, unknown>) => api.post(`/admin/financials/categories/${id}/active`, payload),
    show: (id: number) => api.get(`/admin/financials/categories/${id}`),
  },
  costCentres: {
    list: (params: Record<string, unknown>) => api.get("/admin/financials/cost-centres", { params }),
    create: (payload: Record<string, unknown>) => api.post("/admin/financials/cost-centres", payload),
    update: (id: number, payload: Record<string, unknown>) => api.patch(`/admin/financials/cost-centres/${id}`, payload),
    setActive: (id: number, payload: Record<string, unknown>) => api.post(`/admin/financials/cost-centres/${id}/active`, payload),
    show: (id: number) => api.get(`/admin/financials/cost-centres/${id}`),
  },
  receivables: {
    summary: (params: Record<string, unknown>) => api.get("/admin/financials/receivables/summary", { params }),
    list: (params: Record<string, unknown>) => api.get("/admin/financials/receivables", { params }),
    show: (id: number) => api.get(`/admin/financials/receivables/${id}`),
    exportUrl: (params: Record<string, unknown>) => exportUrl("/admin/financials/receivables/export.csv", params),
  },
  payables: {
    summary: (params: Record<string, unknown>) => api.get("/admin/financials/payables/summary", { params }),
    list: (params: Record<string, unknown>) => api.get("/admin/financials/payables", { params }),
    suppliers: (params: Record<string, unknown>) => api.get("/admin/financials/payables/suppliers", { params }),
    exportUrl: (params: Record<string, unknown>) => exportUrl("/admin/financials/payables/export.csv", params),
  },
  creditLimits: {
    list: (params: Record<string, unknown>) => api.get("/admin/financials/credit-limits", { params }),
    create: (payload: Record<string, unknown>) => api.post("/admin/financials/credit-limits", payload),
    show: (id: number) => api.get(`/admin/financials/credit-limits/${id}`),
    approve: (id: number, payload: Record<string, unknown>) => api.post(`/admin/financials/credit-limits/${id}/approve`, payload),
    reject: (id: number, payload: Record<string, unknown>) => api.post(`/admin/financials/credit-limits/${id}/reject`, payload),
    suspend: (id: number, payload: Record<string, unknown>) => api.post(`/admin/financials/credit-limits/${id}/suspend`, payload),
    remove: (id: number, payload: Record<string, unknown>) => api.post(`/admin/financials/credit-limits/${id}/remove`, payload),
  },
  operationalSummary: {
    get: (params: Record<string, unknown>) => api.get("/admin/financials/operational-summary", { params }),
    exportUrl: (params: Record<string, unknown>) => exportUrl("/admin/financials/operational-summary/export.csv", params),
  },
};

/** Build an authenticated CSV download URL for the current API base. */
function exportUrl(path: string, params: Record<string, unknown>): string {
  const base = getApiBaseUrl().replace(/\/$/, "");
  const query = new URLSearchParams();
  Object.entries(params).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== "") query.set(key, String(value));
  });
  const suffix = query.toString();
  return `${base}${path}${suffix ? `?${suffix}` : ""}`;
}
