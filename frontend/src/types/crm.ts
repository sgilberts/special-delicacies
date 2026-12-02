export interface CrmCategory {
  id: number;
  name: string;
  slug: string;
  description?: string | null;
  assigned_at?: string | null;
  customer_count?: number;
}

export interface CrmSegment {
  key: string;
  label: string;
  description?: string;
  count: number;
}

export interface CrmNote {
  id: number;
  body: string;
  author_name?: string;
  author?: string | null;
  created_at: string;
}

export interface CrmHistoryRow {
  id: number | string;
  kind?: string;
  source?: string;
  label?: string;
  reference: string;
  status: string | null;
  summary?: string;
  financial?: boolean;
  amount?: string | null;
  total_amount?: string | null;
  currency?: string | null;
  occurred_at: string;
}

export interface CrmHistoryMeta {
  current_page: number;
  last_page: number;
  total: number;
  financial_rows_included?: boolean;
}

export interface CrmProfile {
  id: number;
  reference: string;
  name: string;
  email: string | null;
  phone: string;
  joined_at: string;
  categories: CrmCategory[];
  loyalty?: {
    points_balance: number;
    lifetime_earned: number;
    lifetime_redeemed?: number;
    lifetime_reversed?: number;
  } | null;
  marketing_consent?: {
    email_opt_in: boolean;
    sms_opt_in: boolean;
    updated_at?: string | null;
  } | null;
  activity_counts: {
    orders: number;
    catering_requests: number;
    reservations: number;
    feedback: number;
  };
}
