export interface ApiResponse<T = unknown> {
  success: boolean;
  message?: string;
  data: T;
}

export interface AuthUser {
  id: number;
  name: string;
  email: string;
  phone?: string | null;
  email_verified_at?: string | null;
  phone_verified_at?: string | null;
  profile_photo_url?: string | null;
  is_active: boolean;
  roles: string[];
  permissions: string[];
}

export interface WebsiteGalleryItem {
  id: number | string;
  title: string;
  description: string;
  category: string;
  tint?: string;
  image_url?: string | null;
  display_order?: number;
  is_published?: boolean;
  show_in_hero?: boolean;
  hero_active?: boolean;
  hero_sort_order?: number;
  hero_cta_text?: string | null;
  hero_cta_url?: string | null;
}

export interface PublicContentResponse {
  restaurant_name: string;
  restaurant_phone: string;
  restaurant_email: string;
  restaurant_address: string;
  currency: string;
  currency_symbol: string;
  operating_hours: string;
  opening_hours_days: string;
  dine_in_enabled: boolean;
  delivery_enabled: boolean;
  restaurant_logo?: string | null;
  favicon_url?: string | null;
  hero_title: string;
  hero_subtitle: string;
  hero_announcement: string;
  about_story: string;
  about_mission: string;
  social_facebook?: string | null;
  social_instagram?: string | null;
  social_tiktok?: string | null;
  social_x?: string | null;
  footer_description?: string | null;
  footer_copyright?: string | null;
  catering_intro?: string | null;
  reservations_intro?: string | null;
  location_description?: string | null;
  location_map_url?: string | null;
  location_latitude?: string | null;
  location_longitude?: string | null;
  location_directions_url?: string | null;
  /** Administrator-configured default brand accent, applied when the visitor has not chosen one. */
  theme_accent?: string | null;
  /** `solid` fills with the accent, `gradient` paints the configured ramp. */
  theme_color_mode?: "solid" | "gradient" | null;
  /** Administrator-configured gradient stops, in order (two or more when set). */
  theme_gradient?: string[] | null;
  /** Administrator switch for the branded bootstrap loader. */
  page_loader_enabled?: boolean;
  /** Stable fingerprint of the configured brand; versions the logo and favicon URLs. */
  branding_version?: string | null;
  /** Restaurant locality, the source of truth for culinary research. */
  restaurant_city?: string | null;
  restaurant_country?: string | null;
  gallery_items: WebsiteGalleryItem[];
  hero_items: WebsiteGalleryItem[];
}

export interface MenuItem {
  id: number;
  /** Admin endpoints return the raw column; normalised into menu_category_id on load. */
  category_id?: number;
  menu_category_id: number;
  name: string;
  slug: string;
  description: string;
  price: number;
  formatted_price?: string;
  image_url?: string | null;
  is_available: boolean;
  is_featured?: boolean;
  sort_order?: number;
  dietary_tags?: string[];
  preparation_time_minutes?: number;
}

export interface MenuCategory {
  id: number;
  name: string;
  slug: string;
  description?: string | null;
  sort_order?: number;
  display_order?: number;
  is_active: boolean;
  items_count?: number;
  available_items?: MenuItem[];
  items?: MenuItem[];
}

export interface DeliveryZone {
  id: number;
  name: string;
  description?: string | null;
  delivery_fee: number | string;
  is_active: boolean;
}

export type PublicGalleryItem = WebsiteGalleryItem & {
  caption?: string | null;
};

export interface OrderItemRecord {
  id: number;
  menu_item_id: number;
  name: string;
  quantity: number;
  unit_price: number;
  line_total: number;
}

export interface OrderRecord {
  id: number;
  order_number: string;
  order_type: "dine_in" | "takeaway" | "delivery";
  status: string;
  payment_status: string;
  payment_method: string;
  customer_id?: number | null;
  customer_name: string;
  customer_phone: string;
  customer_email?: string | null;
  table_number?: string | null;
  delivery_zone_id?: number | null;
  delivery_zone_name?: string | null;
  delivery_address?: string | null;
  delivery_fee: number;
  subtotal: number;
  total_amount: number;
  notes?: string | null;
  items: OrderItemRecord[];
  created_at: string;
  updated_at: string;
}


export interface ReservationRecord {
  id: number;
  reference: string;
  category_code: string;
  category_name: string;
  customer_id?: number | null;
  customer_name: string;
  customer_email: string;
  customer_phone: string;
  party_size: number;
  starts_at: string;
  ends_at: string;
  status: string;
  seating_area_name: string;
  table_numbers: string[];
  special_requests?: string | null;
  deposit_amount: string;
  created_at: string;
}

/** A quotation or invoice attached to a catering request, as the customer sees it. */
export interface CateringDocumentLine {
  description: string;
  detail?: string | null;
  quantity: string | number;
  unit_price: string | null;
  line_total: string | null;
}

export interface CateringDocumentPayment {
  amount: string;
  currency: string;
  reference: string | null;
  operation_reference: string | null;
  allocated_at: string | null;
  balance_after: string | null;
  reversal: { reason?: string | null; reversed_at?: string | null } | null;
}

export interface CateringDocument {
  /** Present on an invoice the customer can pay from the catering page. */
  id?: number;
  document_number: string;
  document_type: string;
  status: string;
  revision?: number | null;
  issue_date?: string | null;
  expiry_date?: string | null;
  currency: string;
  subtotal: string | null;
  discount_amount: string | null;
  tax_amount: string | null;
  total: string | null;
  terms?: string | null;
  notes?: string | null;
  lines: CateringDocumentLine[];
  payment_summary?: {
    invoice_total: string;
    settled_amount: string;
    credit_applied_amount: string;
    outstanding_balance: string;
    payment_state: string;
    payments: CateringDocumentPayment[];
  };
  /** Canonical payment options and receipts for an issued invoice. */
  invoice_payment?: {
    currency: string;
    invoice_total: string;
    paid_amount: string;
    outstanding_amount: string;
    payment_state: "unpaid" | "partially_paid" | "fully_paid";
    fully_paid: boolean;
    can_pay: boolean;
    online_payment_available: boolean;
    wallet_credit_available: string;
    wallet_available: boolean;
    pending_cash: { id: number; transaction_reference: string; amount: string; currency: string; status: string; requested_at: string | null }[];
    credit_applications: { operation_reference: string; amount: string; currency: string; reason: string; applied_by: string | null; applied_at: string | null }[];
    payments: { transaction_reference: string; provider: string | null; payment_method: string; amount: string; currency: string; status: string; created_at: string | null; verified_at: string | null; received_at: string | null; confirmed_by: string | null }[];
  };
}

export interface CateringTimelineEvent {
  key?: string;
  at?: string | null;
  label?: string;
  status?: string;
}

/**
 * The customer catering payload built by `CateringPresenter`. It is the
 * authoritative shape the API returns; every field is read-only here.
 */
export interface CateringRequestRecord {
  reference: string;
  request_type: string | null;
  status: string;
  event_name: string | null;
  event_type: string | null;
  event_date: string | null;
  service_time: string | null;
  guest_count: number | null;
  venue_name: string | null;
  venue_address: string | null;
  area: string | null;
  fulfilment_method: string | null;
  contact_name: string;
  contact_phone: string;
  contact_email: string;
  additional_info: string | null;
  special_instructions: string | null;
  clarification_message: string | null;
  decline_reason: string | null;
  submitted_at: string | null;
  quoted_at: string | null;
  approved_at: string | null;
  confirmed_at: string | null;
  completed_at: string | null;
  cancelled_at: string | null;
  customer: { name: string } | null;
  organisation: { name: string; reference: string } | null;
  items: {
    menu_item_id: number | null;
    description: string;
    quantity: string | number;
    unit_price: string | null;
    notes: string | null;
    special_instructions: string | null;
  }[];
  quotation: CateringDocument | null;
  invoice: CateringDocument | null;
  order: { order_number: string; status: string; order_type: string; payment_status: string } | null;
  fulfilment: Record<string, unknown> | null;
  timeline: CateringTimelineEvent[];
  next_step: string | null;
  history: { action: string; created_at: string }[];
  /** The clarification conversation: restaurant messages and the customer's replies. */
  clarifications: CateringClarificationMessage[];
  payment_schedule?: unknown;
}

export interface CateringClarificationMessage {
  id: number;
  author_type: "customer" | "staff" | "system";
  author_name: string | null;
  body: string;
  created_at: string;
}


export interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface PaginatedResponse<T> {
  success: boolean;
  data: T[];
  meta: PaginationMeta;
  message?: string;
}

export interface MenuOverviewStats {
  total_categories: number;
  active_categories: number;
  inactive_categories: number;
  total_items: number;
  available_items: number;
  unavailable_items: number;
  recent_items: MenuItem[];
}

export interface ContactFormData {
  name: string;
  email: string;
  phone?: string;
  subject: string;
  message: string;
}

export interface RestaurantTable {
  id: number;
  table_number: string;
  display_name?: string | null;
  capacity: number;
  seating_area_id?: number | null;
  seating_area?: { id: number; name: string; is_active?: boolean; is_bookable?: boolean } | null;
  booking_eligible?: boolean;
  description?: string | null;
  display_order?: number;
  is_active: boolean;
  has_active_qr?: boolean;
  active_qr_code?: TableQrCode | null;
  created_at?: string;
  updated_at?: string;
}

export interface TableQrCode {
  id: number;
  restaurant_table_id: number;
  is_active: boolean;
  revoked_at: string | null;
  qr_url?: string | null;
  created_at?: string;
  updated_at?: string;
  table?: {
    id: number;
    table_number: string;
    capacity: number;
    is_active: boolean;
  };
}

export interface TableStats {
  total: number;
  active: number;
  inactive: number;
  with_qr: number;
}

export interface QrGenerateResult {
  token: string;
  qr_url: string;
  qr_id: number;
  table: {
    id: number;
    table_number: string;
    capacity: number;
    is_active: boolean;
  };
}

export interface CustomerCartItem {
  menu_item_id: number;
  item: MenuItem;
  quantity: number;
  special_instructions?: string;
}

export interface PlacedOrderItem {
  id: number;
  order_id: number;
  menu_item_id: number | null;
  item_name: string;
  unit_price: string;
  quantity: number;
  special_instructions?: string | null;
  line_total: string;
}

export interface PlacedOrder {
  id: number;
  order_number: string;
  order_type: "dine_in" | "delivery" | "pickup";
  restaurant_table_id: number | null;
  delivery_zone_id: number | null;
  delivery_zone?: DeliveryZone | null;
  delivery_address: string | null;
  customer_name: string;
  customer_phone: string;
  customer_notes?: string | null;
  status: string;
  subtotal: string;
  delivery_fee: string;
  total: string;
  grand_total?: string;
  delivery_fee_payment_method?: string | null;
  delivery_fee_payment_status?: string | null;
  payment_method: string;
  payment_status: string;
  payment_details?: PaymentDetails;
  payment_checkout_url?: string;
  items?: PlacedOrderItem[];
  table?: {
    id: number;
    table_number: string;
    capacity: number;
  } | null;
  status_histories?: OrderStatusHistory[];
  created_at: string;
}


export interface OrderItem {
  id: number;
  menu_item_id: number | null;
  item_name: string;
  unit_price: string;
  quantity: number;
  special_instructions: string | null;
  line_total: string;
}

export interface OrderStatusHistory {
  id: number;
  order_id: number;
  previous_status: string | null;
  new_status: string;
  changed_by: number | null;
  note: string | null;
  created_at: string;
}

export interface PaymentDetails {
  method: string;
  status: string;
  gateway_name: string | null;
  gateway_provider: string | null;
  reference: string | null;
  amount: string;
  food_amount?: string;
  delivery_fee?: string;
  delivery_fee_payment_method?: string | null;
  delivery_fee_payment_status?: string | null;
  delivery_fee_confirmed_at?: string | null;
  grand_total?: string;
  transaction_status?: string | null;
  currency?: string | null;
  verified_at?: string | null;
}

export interface AdminDashboardStats {
  period: string;
  date_range: {
    from: string | null;
    to: string | null;
  };
  orders: {
    total: number;
    pending: number;
    confirmed: number;
    preparing: number;
    ready: number;
    out_for_delivery: number;
    delivered: number;
    completed: number;
    cancelled: number;
    active_total: number;
  };
  financials: {
    total_sales: string;
    currency: string;
    currency_symbol: string;
    cash_awaiting_confirmation_count: number;
    cash_awaiting_confirmation_amount: string;
  } | null;
  resources: {
    active_menu_items: number;
    total_menu_items: number;
    active_tables: number;
    total_tables: number;
    active_staff: number;
    total_staff: number;
  };
  breakdown: {
    delivery: {
      total: number;
      active: number;
    };
    dine_in: {
      total: number;
      active: number;
    };
  };
  recent_orders: DineInOrder[];
}

export interface StaffUser {
  id: number;
  name: string;
  email: string;
  phone: string | null;
  is_active: boolean;
  roles?: {
    id: number;
    name: string;
    slug: string;
    description?: string;
    permissions?: PermissionItem[];
  }[];
  created_at?: string;
  updated_at?: string;
}

export interface RoleItem {
  id: number;
  name: string;
  slug: string;
  description: string;
  users_count?: number;
  permissions?: PermissionItem[];
}

export interface PermissionItem {
  id: number;
  name: string;
  slug: string;
  description: string;
  group?: string;
}

export interface AdminAuditLogItem {
  id: number;
  user_id: number | null;
  action: string;
  entity_type: string | null;
  entity_id: string | null;
  description: string;
  old_values: Record<string, unknown> | null;
  new_values: Record<string, unknown> | null;
  ip_address: string | null;
  user_agent: string | null;
  created_at: string;
  user?: {
    id: number;
    name: string;
    email: string;
  } | null;
}

export interface DineInOrder {
  id: number;
  order_number: string;
  order_type: 'dine_in' | 'delivery' | 'pickup';
  status: string;
  restaurant_table_id: number | null;
  delivery_zone_id: number | null;
  delivery_zone?: DeliveryZone | null;
  delivery_address: string | null;
  table?: { id: number; table_number: string; capacity: number } | null;
  customer_name: string;
  customer_phone: string;
  customer_notes: string | null;
  subtotal: string;
  delivery_fee: string;
  total: string;
  grand_total?: string;
  delivery_fee_payment_method?: string | null;
  delivery_fee_payment_status?: string | null;
  payment_method: string;
  payment_status: string;
  payment_details?: PaymentDetails;
  waiter_id: number | null;
  kitchen_staff_id: number | null;
  delivery_staff_id: number | null;
  items: OrderItem[];
  status_histories?: OrderStatusHistory[];
  created_at: string;
  updated_at: string;
}

export interface WebsiteContentData {
  hero_title: string;
  hero_subtitle: string;
  hero_announcement: string | null;
  about_story: string | null;
  about_mission: string | null;
  opening_hours_days: string | null;
  restaurant_name: string | null;
  restaurant_phone: string | null;
  restaurant_email: string | null;
  restaurant_address: string | null;
  restaurant_logo: string | null;
  favicon_url: string | null;
  social_facebook: string | null;
  social_instagram: string | null;
  social_tiktok: string | null;
  social_x: string | null;
  footer_description: string | null;
  footer_copyright: string | null;
  catering_intro: string | null;
  reservations_intro: string | null;
  location_description: string | null;
  location_map_url: string | null;
  location_latitude: string | null;
  location_longitude: string | null;
  location_directions_url: string | null;
  gallery_items: WebsiteGalleryItem[];
}
