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
  description?: string | null;
  category?: string | null;
  image_url: string;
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
  gallery_items: WebsiteGalleryItem[];
  hero_items: WebsiteGalleryItem[];
}

export interface MenuItem {
  id: number;
  menu_category_id: number;
  name: string;
  slug: string;
  description: string;
  price: number;
  formatted_price?: string;
  image_url?: string | null;
  is_available: boolean;
  is_featured?: boolean;
  dietary_tags?: string[];
  preparation_time_minutes?: number;
}

export interface MenuCategory {
  id: number;
  name: string;
  slug: string;
  description?: string | null;
  display_order: number;
  is_active: boolean;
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

export type DineInOrder = OrderRecord;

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

export interface CateringRequestRecord {
  id: number;
  reference: string;
  customer_id?: number | null;
  contact_name: string;
  contact_email: string;
  contact_phone: string;
  event_type: string;
  event_date: string;
  guest_count: number;
  venue_address: string;
  service_style: string;
  budget_estimate: string;
  status: string;
  notes?: string | null;
  created_at: string;
}

