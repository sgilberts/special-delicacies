import api from "@/lib/api";
import customerApi from "@/lib/customerApi";

/**
 * Phase 26 — contracts and recurring meal services API client.
 *
 * Every figure and status is rendered from the backend response. Nothing here
 * recalculates a balance, a price or a schedule.
 */

export interface PageMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export type ContractStatus = "draft" | "submitted" | "approved" | "active" | "suspended" | "expired" | "terminated";
export type ContractType = "corporate" | "school" | "catering" | "other";

export interface OrganisationOption {
  id: number;
  reference: string;
  name: string;
  type: ContractType;
}

export interface ContractRow {
  id: number;
  reference: string;
  title: string;
  contract_type: ContractType;
  status: ContractStatus;
  organisation: { id: number | null; name: string | null; reference: string | null; type: string | null };
  start_date: string | null;
  end_date: string | null;
  billing_frequency: string;
  price_basis: string;
  currency: string;
  contract_value: string | null;
  plan_count: number;
  next_scheduled_service: string | null;
  created_at: string;
  submitted_at: string | null;
  approved_at: string | null;
}

export interface ContractPlan {
  id: number;
  reference: string;
  name: string;
  contract?: { id: number; reference: string; status: string } | null;
  organisation_id?: number;
  meal_type: string;
  menu_name: string;
  menu_item_id: number | null;
  location: string | null;
  unit_price: string;
  default_quantity: number;
  min_quantity: number | null;
  max_quantity: number | null;
  frequency: string;
  service_days: (number | string)[] | null;
  excluded_dates?: string[] | null;
  start_date: string | null;
  end_date: string | null;
  status: string;
  version: number;
  confirmation_cutoff_hours?: number;
  upcoming_occurrences_count?: number | null;
}

export interface ContractOccurrence {
  id: number;
  reference: string;
  service_date: string | null;
  meal_type: string;
  menu_name: string;
  location: string | null;
  planned_quantity: number;
  requested_quantity: number | null;
  confirmed_quantity: number | null;
  confirmation_status: string;
  confirmation_deadline?: string | null;
  operational_status: string;
  unit_price: string;
  price_version?: number;
  currency?: string;
  order: { id?: number; order_number: string; status: string; payment_status?: string; total?: string } | null;
  cancellation_reason?: string | null;
}

export interface ContractAmendment {
  id: number;
  version: number;
  status: string;
  summary: string;
  changes: Record<string, unknown>;
  effective_date: string | null;
  proposed_at: string | null;
  approved_at: string | null;
  decision_reason: string | null;
}

export interface ContractDetail {
  contract: ContractRow;
  organisation: {
    id: number | null;
    reference: string | null;
    name: string | null;
    type: string | null;
    status: string | null;
    business_email: string | null;
    business_phone: string | null;
    address: string | null;
    owner: string | null;
  };
  contacts: { name: string; phone: string; email: string | null };
  locations: { id: number; label: string; address: string | null; contact_name: string | null; contact_phone: string | null; delivery_zone: string | null; is_primary: boolean; is_active: boolean }[];
  duration: { start_date: string | null; end_date: string | null; open_ended: boolean; auto_renew: boolean; renewal_notice_days: number | null };
  plans: ContractPlan[];
  /** Occurrences are read page by page from the occurrence register instead. */
  next_scheduled_service: string | null;
  billing: {
    frequency: string;
    price_basis: string;
    currency: string;
    payment_terms_days: number | null;
    payment_terms: string | null;
    contract_value: string | null;
    invoices: { occurrence: string; document_number: string; issue_date: string | null; currency: string; total: string; outstanding: string }[];
    outstanding_balance: string | null;
  };
  dietary: { contract_requirements: string | null; plans: { plan: string; notes: string | null }[] };
  service_levels: string | null;
  documents: unknown[];
  amendments: ContractAmendment[];
  activity: { id: number; action: string; from_status: string | null; to_status: string | null; reason: string | null; actor: string; metadata: Record<string, unknown> | null; created_at: string }[];
  definitions: Record<string, string>;
}

export interface OccurrenceRow extends ContractOccurrence {
  menu_item_id: number | null;
  plan: { id: number; reference: string; name: string; min_quantity: number | null; max_quantity: number | null } | null;
  contract: { id: number; reference: string; title: string; status: string } | null;
  organisation: { id: number; name: string } | null;
  dietary_breakdown: Record<string, unknown> | null;
  confirmed_at: string | null;
  exception_note: string | null;
  events?: { id: number; action: string; reason: string | null; metadata: Record<string, unknown> | null; actor: string; created_at: string }[];
}

export const contractsApi = {
  organisations: () => api.get<{ data: OrganisationOption[] }>("/admin/contracts/organisations"),
  list: (params: Record<string, unknown>) => api.get("/admin/contracts", { params }),
  create: (payload: Record<string, unknown>) => api.post("/admin/contracts", payload),
  show: (id: number) => api.get<{ data: ContractDetail }>(`/admin/contracts/${id}`),
  update: (id: number, payload: Record<string, unknown>) => api.patch(`/admin/contracts/${id}`, payload),
  submit: (id: number) => api.post(`/admin/contracts/${id}/submit`),
  approve: (id: number) => api.post(`/admin/contracts/${id}/approve`),
  activate: (id: number) => api.post(`/admin/contracts/${id}/activate`),
  suspend: (id: number, reason: string) => api.post(`/admin/contracts/${id}/suspend`, { reason }),
  resume: (id: number) => api.post(`/admin/contracts/${id}/resume`),
  expire: (id: number) => api.post(`/admin/contracts/${id}/expire`),
  terminate: (id: number, reason: string) => api.post(`/admin/contracts/${id}/terminate`, { reason }),
  renew: (id: number, payload: Record<string, unknown>) => api.post(`/admin/contracts/${id}/renew`, payload),
  proposeAmendment: (id: number, payload: Record<string, unknown>) => api.post(`/admin/contracts/${id}/amendments`, payload),
  approveAmendment: (id: number, amendmentId: number, reason?: string) =>
    api.post(`/admin/contracts/${id}/amendments/${amendmentId}/approve`, { reason: reason ?? null }),
  rejectAmendment: (id: number, amendmentId: number, reason: string) =>
    api.post(`/admin/contracts/${id}/amendments/${amendmentId}/reject`, { reason }),
};

export const plansApi = {
  list: (params: Record<string, unknown>) => api.get("/admin/recurring-plans", { params }),
  forContract: (contractId: number, params: Record<string, unknown> = {}) =>
    api.get(`/admin/contracts/${contractId}/plans`, { params }),
  create: (contractId: number, payload: Record<string, unknown>) => api.post(`/admin/contracts/${contractId}/plans`, payload),
  show: (id: number) => api.get(`/admin/recurring-plans/${id}`),
  update: (id: number, payload: Record<string, unknown>) => api.patch(`/admin/recurring-plans/${id}`, payload),
  activate: (id: number) => api.post(`/admin/recurring-plans/${id}/activate`),
  pause: (id: number) => api.post(`/admin/recurring-plans/${id}/pause`),
  resume: (id: number) => api.post(`/admin/recurring-plans/${id}/resume`),
  complete: (id: number) => api.post(`/admin/recurring-plans/${id}/complete`),
  terminate: (id: number, reason: string) => api.post(`/admin/recurring-plans/${id}/terminate`, { reason }),
  generate: (id: number, payload: Record<string, unknown>) => api.post(`/admin/recurring-plans/${id}/generate`, payload),
  occurrences: (id: number, params: Record<string, unknown> = {}) =>
    api.get(`/admin/recurring-plans/${id}/occurrences`, { params }),
};

export const occurrencesApi = {
  list: (params: Record<string, unknown>) => api.get("/admin/recurring-occurrences", { params }),
  show: (id: number) => api.get<{ data: OccurrenceRow }>(`/admin/recurring-occurrences/${id}`),
  confirm: (id: number, payload: Record<string, unknown>) => api.post(`/admin/recurring-occurrences/${id}/confirm`, payload),
  cancel: (id: number, reason: string) => api.post(`/admin/recurring-occurrences/${id}/cancel`, { reason }),
  generateOrder: (id: number) => api.post(`/admin/recurring-occurrences/${id}/generate-order`),
  generateForDate: (payload: Record<string, unknown>) => api.post("/admin/recurring-occurrences/generate-orders", payload),
};

export const organisationContractsApi = {
  list: (organisationId: number) => customerApi.get(`/customer/organisations/${organisationId}/contracts`),
  show: (organisationId: number, contractId: number) =>
    customerApi.get(`/customer/organisations/${organisationId}/contracts/${contractId}`),
  occurrences: (organisationId: number, params: Record<string, unknown> = {}) =>
    customerApi.get(`/customer/organisations/${organisationId}/recurring-occurrences`, { params }),
  confirm: (organisationId: number, occurrenceId: number, confirmedQuantity: number, reason?: string) =>
    customerApi.post(`/customer/organisations/${organisationId}/recurring-occurrences/${occurrenceId}/confirm`, {
      confirmed_quantity: confirmedQuantity,
      reason: reason ?? null,
    }),
};
