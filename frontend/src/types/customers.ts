export interface CustomerMembership {
  organisation: string | null;
  role: string;
  status: string;
}

export interface CustomerActivityEvent {
  action: string;
  occurred_at: string;
  actor: string | null;
  fields: string[];
}

export interface CustomerFinancials {
  currency: string;
  payments_received: string;
  payments_count: number;
  deposits_total: string;
  deposits_count: number;
  outstanding_invoices: string;
  outstanding_invoice_count: number;
  credit_balance: string;
  refunds_total: string;
  refunds_confirmed_count: number;
  refunds_pending_count: number;
  last_payment_at: string | null;
}

export interface CustomerDetail {
  id: number;
  reference: string;
  name: string;
  email: string | null;
  phone: string;
  customer_type: "individual" | "corporate" | "school" | string;
  status: "active" | "archived" | "suspended" | string;
  email_verified: boolean;
  phone_verified: boolean;
  joined_at: string;
  last_activity_at: string | null;
  memberships: CustomerMembership[];
}

export interface CustomerFormValues {
  name: string;
  email: string;
  phone: string;
}

export interface CustomerSummary {
  id: number;
  reference: string;
  name: string;
  email: string | null;
  phone: string;
  customer_type: string;
  status: string;
  joined_at?: string;
}

