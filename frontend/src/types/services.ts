export type FinancialStatus = "not_billed" | "unpaid" | "deposit_paid" | "partially_paid" | "fully_paid" | "refunded";

/** What a service owes, reported separately from whether it has happened. */
export interface ServiceFinancials {
  currency: string;
  status: FinancialStatus;
  status_label: string;
  total: string;
  deposit: string;
  paid: string;
  refunded: string;
  outstanding: string;
  service_completed: boolean;
  completed_with_balance: boolean;
}

export type ServiceKind = "reservations" | "bookings" | "bulk";
export type ServiceState = "pending" | "confirmed" | "completed" | "closed";

export interface ServiceMoney {
  currency: string;
  invoices: number;
  invoiced: string;
  paid: string;
  outstanding: string;
  owing: number;
  completed_owing: number;
  partially_paid: number;
  fully_paid: number;
}

export interface ServiceSection {
  total: number;
  pending: number;
  confirmed: number;
  completed: number;
  closed: number;
  upcoming: number;
  /** Null when the viewer has no financial access to this section. */
  money: ServiceMoney | null;
}

export interface ServiceSummary {
  sections: Record<ServiceKind, ServiceSection | null>;
  recent_payments: Array<{ id: number; title: string; body: string | null; read: boolean; created_at: string | null }>;
}

export interface ServiceRow {
  id: number;
  source: "reservation" | "catering" | "corporate" | "school";
  reference: string;
  customer: string | null;
  contact_phone: string | null;
  detail: string | null;
  party_size: number | null;
  fulfilment: string | null;
  scheduled_on: string | null;
  scheduled_time: string | null;
  status: string;
  state: ServiceState;
  path: string;
  invoice: { id: number; number: string } | null;
  financials: ServiceFinancials | null;
}

export interface ServicePayment {
  reference: string;
  purpose: string;
  method: string;
  amount: string;
  applied: string;
  currency: string;
  status: string;
  at: string | null;
}
