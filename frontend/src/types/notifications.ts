/** Recorded on staff notifications about a payment for a booked service. */
export interface PaymentNotificationDetails {
  service_type: string;
  service_reference: string;
  customer_name: string | null;
  customer_reference: string | null;
  payment_reference: string;
  invoice_reference: string | null;
  payment_method: string;
  paid_at: string | null;
  amount: string;
  previously_paid: string;
  paid: string;
  total: string;
  outstanding: string;
  unapplied: string;
  financial_status_label: string;
}

export interface NotificationRecord {
  id: number;
  category: string;
  category_label: string;
  event: string;
  title: string;
  body: string | null;
  details?: PaymentNotificationDetails | null;
  reference: string | null;
  action_path: string | null;
  action_label: string | null;
  subject_type: string | null;
  subject_id: number | null;
  status: string | null;
  event_at: string | null;
  read_at: string | null;
  created_at: string | null;
  customer?: { id: number; name: string; email: string | null; phone: string | null } | null;
  can_delete?: boolean;
  detail_url?: string;
}

export interface NotificationListResponse {
  notifications: NotificationRecord[];
  unread_count: number;
  meta?: { current_page: number; last_page: number; per_page: number; total: number };
}
