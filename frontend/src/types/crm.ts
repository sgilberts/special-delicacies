/**
 * Phase 20 — CRM, loyalty, voucher and marketing contracts.
 *
 * These mirror the API payloads exactly. Nothing here computes a financial
 * value: the backend owns every calculation.
 */

export interface CrmCategory {
  slug: string;
  name: string;
  description: string | null;
  is_active: boolean;
  sort_order: number;
}

export interface CrmCustomerRow {
  id: number;
  reference: string;
  name: string;
  email: string | null;
  phone: string;
  status: string;
  categories: string[];
  points_balance: number | null;
  last_activity_at: string | null;
}

export interface CrmCategoryAssignment {
  slug: string | null;
  name: string | null;
  source: string;
  assigned_at: string | null;
  assigned_by: string | null;
}

export interface CrmProfile {
  id: number;
  reference: string;
  name: string;
  email: string | null;
  phone: string;
  status: string;
  customer_type: string;
  email_verified: boolean;
  phone_verified: boolean;
  joined_at: string;
  last_activity_at: string | null;
  categories: CrmCategoryAssignment[];
  activity_counts: { orders: number; catering_requests: number; reservations: number; feedback: number };
  last_feedback_at: string | null;
  loyalty?: { enrolled: boolean; points_balance: number; lifetime_earned: number; lifetime_reversed: number; status: string | null };
  marketing_consent?: Record<string, { consented: boolean; state: string | null; source: string | null; recorded_at: string | null; channel_available: boolean }>;
}

export interface CrmHistoryRow {
  source: string;
  reference: string;
  occurred_at: string | null;
  status: string | null;
  label: string;
  link: string;
  financial: boolean;
  amount: string | null;
  currency: string | null;
}

export interface CrmHistoryMeta {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
  sources: string[];
  truncated: boolean;
  financial_rows_included: boolean;
}

export interface CrmSegment {
  key: string;
  label: string;
  description: string;
  threshold: number;
  count: number;
}

export interface CrmNote {
  id: number;
  body: string;
  is_pinned: boolean;
  author: string | null;
  created_at: string;
}

export interface LoyaltySettings {
  is_enabled: boolean;
  currency: string;
  earning_basis: string;
  points_per_unit: string;
  rounding_mode: string;
  award_trigger: string;
  include_delivery_fee: boolean;
  expiry_months: number | null;
  minimum_qualifying_amount: string | null;
  maximum_points_per_source: number | null;
  earning_scope: string[];
  redemption_enabled: boolean;
  rewards_available: boolean;
  updated_at: string | null;
  updated_by: string | null;
  history: { changed_at: string; changed_by: string | null; previous: Record<string, unknown> | null; new: Record<string, unknown> | null }[];
  redemption?: { enabled: boolean; message: string | null };
}

export interface LoyaltyAccountRow {
  customer_id: number;
  customer: { id: number; name: string; phone: string; email: string | null } | null;
  points_balance: number;
  lifetime_earned: number;
  lifetime_reversed: number;
  status: string;
}

export interface LoyaltyEntry {
  id: number;
  entry_type: string;
  points: number;
  balance_after: number;
  eligible_amount: string | null;
  currency: string | null;
  earning_rate: string | null;
  source_type: string | null;
  source_id: number | null;
  source_reference: string | null;
  reason: string | null;
  created_at: string;
}

export interface LoyaltyRewardRow {
  id: number;
  name: string;
  description: string | null;
  points_cost: number;
  is_active: boolean;
  service_scope: string;
}

export interface VoucherRow {
  id: number;
  code: string;
  name: string;
  description: string | null;
  discount_type: string;
  discount_value: string;
  currency: string;
  minimum_order_value: string | null;
  starts_at: string | null;
  ends_at: string | null;
  usage_limit_total: number | null;
  usage_limit_per_customer: number | null;
  eligibility: string;
  service_scope: string;
  is_active: boolean;
  issued_count: number;
  redeemed_count: number;
  apply_to_order_total: boolean;
  created_at: string;
}

export interface VoucherRedemptionRow {
  id: number;
  customer: { id: number; name: string } | null;
  subject_type: string;
  subject_id: number;
  discount_amount: string;
  currency: string;
  status: string;
  applied_at: string;
  reversed_at: string | null;
  reversal_reason: string | null;
}

export interface FeedbackRow {
  id: number;
  reference: string;
  rating: number | null;
  comment: string | null;
  status: string;
  source: string;
  submitted_at: string;
  response_body: string | null;
  responded_at: string | null;
  customer: { id: number; name: string; phone: string } | null;
  moderated_at?: string | null;
  moderation_note?: string | null;
  moderated_by?: string | null;
}

export interface ConsentChannelState {
  state: string | null;
  source: string | null;
  recorded_at: string | null;
}

export interface ConsentRow {
  customer: { id: number; name: string; email: string | null; phone: string | null };
  channels: Record<string, ConsentChannelState>;
}

export interface CampaignRow {
  id: number;
  name: string;
  channel: string;
  subject: string;
  body: string;
  status: string;
  estimated_recipients: number | null;
  approved_at: string | null;
  approved_by: string | null;
  created_at: string;
  recipients: Record<string, number>;
}
