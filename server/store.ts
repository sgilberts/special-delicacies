export interface SeedUser {
  id: number;
  name: string;
  email: string;
  phone: string;
  password: string;
  is_active: boolean;
  email_verified_at: string | null;
  phone_verified_at: string | null;
  profile_photo_url: string | null;
  roles: string[];
  permissions: string[];
}

export interface SeedCustomer {
  id: number;
  reference: string;
  name: string;
  email: string | null;
  phone: string;
  password: string;
  customer_type: "individual" | "corporate" | "school";
  status: "active" | "archived" | "suspended";
  email_verified: boolean;
  phone_verified: boolean;
  email_verified_at: string | null;
  phone_verified_at: string | null;
  joined_at: string;
  last_activity_at: string | null;
  categories: string[];
  loyalty_points: number;
  credit_balance: number;
}

export interface OrderRecord {
  id: number;
  order_number: string;
  order_type: "dine_in" | "delivery" | "takeaway";
  status: "pending" | "confirmed" | "preparing" | "ready" | "out_for_delivery" | "delivered" | "completed" | "cancelled";
  payment_status: "pending" | "paid" | "failed";
  payment_method: string;
  customer_id: number | null;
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
  items: Array<{
    id: number;
    menu_item_id: number;
    name: string;
    quantity: number;
    unit_price: number;
    line_total: number;
  }>;
  created_at: string;
  updated_at: string;
}

export interface ReservationRecord {
  id: number;
  reference: string;
  category_code: string;
  category_name: string;
  customer_id: number | null;
  customer_name: string;
  customer_email: string;
  customer_phone: string;
  party_size: number;
  starts_at: string;
  ends_at: string;
  status: "pending" | "confirmed" | "seated" | "completed" | "cancelled";
  seating_area_name: string;
  table_numbers: string[];
  special_requests?: string | null;
  deposit_amount: string;
  created_at: string;
}

export interface CateringRequestRecord {
  id: number;
  reference: string;
  customer_id: number | null;
  contact_name: string;
  contact_email: string;
  contact_phone: string;
  event_type: string;
  event_date: string;
  guest_count: number;
  venue_address: string;
  service_style: string;
  budget_estimate: string;
  status: "submitted" | "quoted" | "approved" | "confirmed" | "completed" | "declined";
  notes?: string | null;
  created_at: string;
}

export interface ChatMessageRecord {
  id: number;
  client_message_id: string | null;
  author_kind: "visitor" | "staff" | "system";
  message_type: "text" | "image" | "video" | "document" | "voice";
  body: string | null;
  deleted: boolean;
  attachment_name: string | null;
  attachment_url: string | null;
  thumbnail_url: string | null;
  created_at: string;
  sent_at: string;
  delivered_at: string | null;
  read_at: string | null;
}

export interface ChatConversationRecord {
  public_id: string;
  visitor_channel: string;
  visitor_token: string;
  visitor_name: string;
  visitor_email: string;
  status: "open" | "closed";
  assigned: boolean;
  messages: ChatMessageRecord[];
  updated_at: string;
}

const nowIso = () => new Date().toISOString();

const ALL_PERMISSIONS = [
  "menu.view", "menu.manage", "menu.price.edit",
  "menu.categories.view", "menu.categories.create", "menu.categories.update", "menu.categories.delete",
  "menu.items.view", "menu.items.create", "menu.items.update", "menu.items.delete", "menu.items.update_price", "menu.items.update_availability",
  "orders.view", "orders.create", "orders.status.update", "orders.confirm", "orders.prepare", "orders.ready", "orders.deliver", "orders.complete", "orders.cancel",
  "tables.view", "tables.create", "tables.manage", "tables.qr.view", "tables.qr.generate",
  "kitchen.view", "production.view", "production.packaging.view",
  "delivery.orders.view", "delivery.orders.dispatch", "delivery.dispatch.view", "deliveries.view", "fleet.view", "delivery_zones.view", "delivery_zones.manage",
  "reservations.view", "reservations.manage", "reservations.approve", "reservations.resources.manage",
  "catering.requests.view", "catering.quotations.manage", "catering.orders.view", "catering.orders.confirm", "catering.production.view", "catering.fulfilment.manage",
  "weekly_menus.view", "weekly_menus.manage", "corporate_orders.view", "corporate_orders.manage", "corporate_orders.approve",
  "school_accounts.view", "school_accounts.manage", "school_orders.view", "school_orders.manage", "school_orders.approve", "school_orders.production.view",
  "commercial_documents.view", "commercial_documents.manage",
  "financials.view", "financials.categories.view", "financials.receivables.view", "financials.payables.view",
  "financials.credit_limits.view", "financials.credit_limits.set", "financials.cost_centres.view", "financials.operational_summary.view",
  "financials.allocations.view", "financials.allocations.manage", "financials.deposits.view", "financials.deposits.manage",
  "financials.customer_credit.view", "financials.customer_credit.manage", "financials.refunds.view", "financials.refunds.initiate", "financials.refunds.approve",
  "financials.credit_notes.view", "financials.credit_notes.create", "financials.credit_notes.approve",
  "financials.credit_reversals.view", "financials.credit_reversals.initiate", "financials.credit_reversals.approve",
  "reports.dashboard.view", "reports.catering.view", "reports.corporate.view", "reports.school.view",
  "reports.production.view", "reports.delivery.view", "reports.reservations.view", "reports.quotations.view",
  "reports.receivables.view", "reports.payments.view", "reports.refunds.view", "reports.customers.view", "reports.exceptions.view",
  "customers.view", "customers.create", "customers.update", "customers.archive", "customers.restore", "customers.view_financials",
  "crm.view", "crm.manage_categories", "crm.manage_notes", "crm.view_history", "crm.view_feedback",
  "loyalty.view", "loyalty.manage", "marketing.view", "marketing.manage_vouchers",
  "inventory.view", "inventory.manage", "inventory.view_reports", "suppliers.view", "procurement.view", "procurement.view_reports",
  "recipes.view", "ingredient_requirements.view", "production_ingredients.view",
  "contracts.view", "recurring_meals.view",
  "business_intelligence.dashboard.view", "forecasting.ingredients.view", "forecasting.production.view", "forecasting.purchasing.view",
  "forecasting.menu.view", "business_intelligence.sales.view", "business_intelligence.reservations.view", "business_intelligence.events.view",
  "business_intelligence.anomalies.view", "business_intelligence.ai_assistant.use",
  "chat.view_assigned", "chat.view_all", "chat.manage_settings", "chat.receive",
  "staff.view", "staff.manage", "roles.manage", "settings.view", "settings.manage", "content.manage", "audit.view", "reverb.monitor",
];

function svgCard(title: string, subtitle: string, bg: string, accent: string): string {
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="720" viewBox="0 0 1200 720"><defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="1"><stop offset="0%" stop-color="${bg}"/><stop offset="100%" stop-color="#14110f"/></linearGradient></defs><rect width="1200" height="720" fill="url(#g)"/><circle cx="960" cy="180" r="220" fill="${accent}" opacity="0.18"/><circle cx="220" cy="560" r="260" fill="${accent}" opacity="0.12"/><text x="80" y="340" font-family="Georgia, serif" font-size="56" font-weight="bold" fill="#ffffff">${title}</text><text x="80" y="400" font-family="sans-serif" font-size="26" fill="#e4ddd3">${subtitle}</text></svg>`;
  return `data:image/svg+xml;utf8,${encodeURIComponent(svg)}`;
}

export const db = {
  settings: {
    restaurant_name: "Special Delicacies",
    restaurant_phone: "+233 30 123 4567",
    restaurant_email: "contact@special-delicacies.local",
    restaurant_address: "100 Gourmet Boulevard, Culinary Quarter, Accra",
    currency: "GHS",
    currency_symbol: "GH₵",
    timezone: "Africa/Accra",
    operating_hours: "11:00 - 22:00",
    opening_hours_days: "Monday – Sunday: 11:00 AM – 10:00 PM",
    dine_in_enabled: true,
    delivery_enabled: true,
    default_payment_method: "pay_on_delivery",
    restaurant_logo: null as string | null,
    favicon_url: "/favicon.svg",
    hero_title: "Special Delicacies",
    hero_subtitle: "Authentic Ghanaian & Continental cuisine crafted with seasonal ingredients, served in our Accra dining room or delivered warm to your table.",
    hero_announcement: "Fine Dining · Takeaway · Event Catering",
    about_story:
      "Special Delicacies was founded with a singular conviction: that exceptional food brings communities together. What began as a humble family kitchen in Accra has grown into a culinary destination where guests gather for smoky charcoal jollof, fresh Atlantic tilapia, slow-braised stews, and refined continental plates.",
    about_mission: "Quality Food, Community First, Excellence Always",
  },

  galleryItems: [
    {
      id: 1,
      title: "Signature Smoky Party Jollof & Charcoal Chicken",
      description: "Aged jasmine rice simmered in slow-roasted plum tomato and ginger reduction, plated with herb-marinated grilled chicken.",
      category: "Signature Dishes",
      image_url: "/images/hero-jollof.jpg",
      display_order: 1,
      is_published: true,
      show_in_hero: true,
      hero_active: true,
      hero_sort_order: 1,
      hero_cta_text: "Explore Our Menu",
      hero_cta_url: "/menu",
    },
    {
      id: 2,
      title: "Accra Dining Room & Private Tasting Terrace",
      description: "Reserve an intimate candlelit table, a garden terrace seating area, or book the full venue for milestone celebrations.",
      category: "Dining Room",
      image_url: "/images/hero-dining.jpg",
      display_order: 2,
      is_published: true,
      show_in_hero: true,
      hero_active: true,
      hero_sort_order: 2,
      hero_cta_text: "Book a Table",
      hero_cta_url: "/reservations",
    },
    {
      id: 3,
      title: "Executive Catering & Bespoke Events",
      description: "Full-service event catering, corporate weekly lunch programmes, and school nutrition kitchens across Accra.",
      category: "Events & Catering",
      image_url: "/images/hero-banquet.jpg",
      display_order: 3,
      is_published: true,
      show_in_hero: true,
      hero_active: true,
      hero_sort_order: 3,
      hero_cta_text: "Request Catering Quote",
      hero_cta_url: "/catering",
    },
    {
      id: 4,
      title: "Whole Charcoal-Grilled Tilapia & Banku",
      description: "Fresh Volta tilapia rubbed with green herb shito and served with silky hand-turned banku and crisp pepper relish.",
      category: "From the Grill",
      image_url: "/images/dish-tilapia-banku.jpg",
      display_order: 4,
      is_published: true,
      show_in_hero: false,
      hero_active: false,
    },
    {
      id: 5,
      title: "Waakye Royal Platter & Spiced Kelewele",
      description: "Steamed sorghum-leaf rice and black-eyed peas paired with crispy spiced plantains, braised stew, and avocado.",
      category: "Signature Dishes",
      image_url: "/images/dish-waakye-kelewele.jpg",
      display_order: 5,
      is_published: true,
      show_in_hero: false,
      hero_active: false,
    },
    {
      id: 6,
      title: "Chilled Sobolo & Suya-Crusted Grill",
      description: "Artisanal spiced hibiscus coolers served alongside charcoal-seared suya lamb chops and house citrus infusions.",
      category: "Drinks & Grill",
      image_url: "/images/drink-sobolo-grill.jpg",
      display_order: 6,
      is_published: true,
      show_in_hero: false,
      hero_active: false,
    },
  ],

  staffUsers: [
    {
      id: 1,
      name: "Restaurant Super Admin",
      email: "super-admin@special-delicacies.local",
      phone: "+233200000001",
      password: "password",
      is_active: true,
      email_verified_at: nowIso(),
      phone_verified_at: nowIso(),
      profile_photo_url: null,
      roles: ["super-admin"],
      permissions: ALL_PERMISSIONS,
    },
    {
      id: 2,
      name: "Kofi Mensah",
      email: "waiter@special-delicacies.local",
      phone: "+233200000002",
      password: "password",
      is_active: true,
      email_verified_at: nowIso(),
      phone_verified_at: nowIso(),
      profile_photo_url: null,
      roles: ["waiter-waitress"],
      permissions: ["orders.view", "orders.create", "orders.confirm", "orders.deliver", "orders.complete", "tables.view", "reservations.view", "menu.view"],
    },
    {
      id: 3,
      name: "Chef Kwame",
      email: "kitchen@special-delicacies.local",
      phone: "+233200000003",
      password: "password",
      is_active: true,
      email_verified_at: nowIso(),
      phone_verified_at: nowIso(),
      profile_photo_url: null,
      roles: ["kitchen-staff"],
      permissions: ["orders.view", "orders.prepare", "orders.ready", "kitchen.view", "production.view", "recipes.view", "menu.view"],
    },
    {
      id: 4,
      name: "Emmanuel Rider",
      email: "delivery@special-delicacies.local",
      phone: "+233200000004",
      password: "password",
      is_active: true,
      email_verified_at: nowIso(),
      phone_verified_at: nowIso(),
      profile_photo_url: null,
      roles: ["delivery-staff"],
      permissions: ["delivery.orders.view", "driver.deliveries.view_own", "deliveries.view"],
    },
  ] as SeedUser[],

  customers: [
    {
      id: 1,
      reference: "CUST-0001",
      name: "Ama Mensah",
      email: "ama@example.com",
      phone: "+233244000001",
      password: "password",
      customer_type: "individual",
      status: "active",
      email_verified: true,
      phone_verified: true,
      email_verified_at: nowIso(),
      phone_verified_at: nowIso(),
      joined_at: "2026-01-15T10:00:00Z",
      last_activity_at: nowIso(),
      categories: ["individual", "vip"],
      loyalty_points: 1450,
      credit_balance: 250.0,
    },
    {
      id: 2,
      reference: "CUST-0002",
      name: "Kwabena Boateng",
      email: "kwabena@goldcoastventures.gh",
      phone: "+233244000002",
      password: "password",
      customer_type: "corporate",
      status: "active",
      email_verified: true,
      phone_verified: true,
      email_verified_at: nowIso(),
      phone_verified_at: nowIso(),
      joined_at: "2026-03-02T09:30:00Z",
      last_activity_at: nowIso(),
      categories: ["corporate"],
      loyalty_points: 3200,
      credit_balance: 1200.0,
    },
  ] as SeedCustomer[],

  menuCategories: [
    { id: 1, name: "Starters & Small Plates", slug: "starters", description: "Crisp bites and warm broths to open your meal.", display_order: 1, is_active: true },
    { id: 2, name: "Ghanaian Classics", slug: "ghanaian-classics", description: "Time-honoured heritage dishes finished over live charcoal.", display_order: 2, is_active: true },
    { id: 3, name: "From the Grill & Mains", slug: "grill-mains", description: "Prime cuts and fresh coastal catch grilled to order.", display_order: 3, is_active: true },
    { id: 4, name: "Sides & Accompaniments", slug: "sides", description: "Traditional and seasonal pairings.", display_order: 4, is_active: true },
    { id: 5, name: "Drinks & House Infusions", slug: "drinks", description: "Cold-pressed tropical juices, sobolo & mocktails.", display_order: 5, is_active: true },
  ],

  menuItems: [
    {
      id: 1,
      menu_category_id: 1,
      name: "Spiced Kelewele & Roasted Groundnuts",
      slug: "spiced-kelewele",
      description: "Ripe plantain cubes tossed in ginger, cloves, nutmeg, and bird's eye chilli, served crisp with roasted peanuts.",
      price: 55.0,
      image_url: "/images/dish-waakye-kelewele.jpg",
      is_available: true,
      is_featured: true,
      dietary_tags: ["Vegan", "Gluten-Free"],
      preparation_time_minutes: 12,
    },
    {
      id: 2,
      menu_category_id: 1,
      name: "Peppered Snail & Yam Croquettes",
      slug: "peppered-snail-croquettes",
      description: "Crispy Pona yam croquettes paired with tender snails glazed in smoky habanero-tomato reduction.",
      price: 110.0,
      image_url: "/images/drink-sobolo-grill.jpg",
      is_available: true,
      is_featured: false,
      dietary_tags: ["House Special"],
      preparation_time_minutes: 18,
    },
    {
      id: 3,
      menu_category_id: 2,
      name: "Signature Smoky Party Jollof & Charcoal Chicken",
      slug: "smoky-jollof-chicken",
      description: "Fragrant tomato-pepper rice steamed over wood embers with marinated quarter chicken, coleslaw, and house shito.",
      price: 135.0,
      image_url: "/images/hero-jollof.jpg",
      is_available: true,
      is_featured: true,
      dietary_tags: ["Bestseller"],
      preparation_time_minutes: 20,
    },
    {
      id: 4,
      menu_category_id: 2,
      name: "Waakye Royal Platter",
      slug: "waakye-royal-platter",
      description: "Sorghum-leaf rice and black-eyed peas with braised beef stew, gari foto, talia, boiled egg, avocado, and fried plantain.",
      price: 145.0,
      image_url: "/images/dish-waakye-kelewele.jpg",
      is_available: true,
      is_featured: true,
      dietary_tags: ["Chef's Pick"],
      preparation_time_minutes: 15,
    },
    {
      id: 5,
      menu_category_id: 2,
      name: "Red-Red & Crispy Tilapia Strips",
      slug: "red-red-tilapia",
      description: "Slow-simmered black-eyed bean stew in unrefined red palm oil with sweet fried plantain and spiced fish fillets.",
      price: 120.0,
      image_url: "/images/dish-tilapia-banku.jpg",
      is_available: true,
      is_featured: false,
      dietary_tags: ["Dairy-Free"],
      preparation_time_minutes: 18,
    },
    {
      id: 6,
      menu_category_id: 3,
      name: "Whole Grilled Volta Tilapia & Banku",
      slug: "grilled-tilapia-banku",
      description: "Whole fresh tilapia marinated in ginger, garlic, and basil, charcoal-grilled and served with two balls of banku and green & red pepper.",
      price: 185.0,
      image_url: "/images/dish-tilapia-banku.jpg",
      is_available: true,
      is_featured: true,
      dietary_tags: ["Bestseller", "Gluten-Free"],
      preparation_time_minutes: 28,
    },
    {
      id: 7,
      menu_category_id: 3,
      name: "Suya-Crusted Lamb Chops",
      slug: "suya-lamb-chops",
      description: "Grilled lamb cutlets dusted in roasted peanut suya spice, served with yam mash and charred broccolini.",
      price: 265.0,
      image_url: "/images/drink-sobolo-grill.jpg",
      is_available: true,
      is_featured: true,
      dietary_tags: ["Fine Dining"],
      preparation_time_minutes: 25,
    },
    {
      id: 8,
      menu_category_id: 3,
      name: "Herb-Glazed Atlantic Salmon",
      slug: "herb-atlantic-salmon",
      description: "Pan-seared salmon fillet over coconut-lemongrass rice with sautéed greens and citrus butter.",
      price: 245.0,
      image_url: "/images/dish-tilapia-banku.jpg",
      is_available: true,
      is_featured: false,
      dietary_tags: ["Gluten-Free"],
      preparation_time_minutes: 22,
    },
    {
      id: 9,
      menu_category_id: 4,
      name: "Fried Yam Chips & Chofi Sauce",
      slug: "fried-yam-chips",
      description: "Hand-cut Pona yam batons fried golden with house-blended black shito and fresh tomato-onion salsa.",
      price: 50.0,
      image_url: "/images/dish-waakye-kelewele.jpg",
      is_available: true,
      is_featured: false,
      dietary_tags: ["Vegan"],
      preparation_time_minutes: 12,
    },
    {
      id: 10,
      menu_category_id: 5,
      name: "Spiced Hibiscus Sobolo Cooler",
      slug: "spiced-sobolo",
      description: "Chilled hibiscus petal infusion brewed with fresh pineapple, cloves, negro pepper, and crushed ginger.",
      price: 35.0,
      image_url: "/images/drink-sobolo-grill.jpg",
      is_available: true,
      is_featured: true,
      dietary_tags: ["Vegan", "House-Made"],
      preparation_time_minutes: 5,
    },
    {
      id: 11,
      menu_category_id: 5,
      name: "Fresh Pineapple, Ginger & Mint Press",
      slug: "pineapple-ginger-press",
      description: "Cold-pressed Aburi sugar-loaf pineapple blended with fiery local ginger and garden mint.",
      price: 40.0,
      image_url: "/images/drink-sobolo-grill.jpg",
      is_available: true,
      is_featured: false,
      dietary_tags: ["Vegan", "No Added Sugar"],
      preparation_time_minutes: 5,
    },
  ],

  deliveryZones: [
    { id: 1, name: "Accra Central", description: "Ministries, High Street, Makola, and Central Business District", delivery_fee: 15.0, is_active: true },
    { id: 2, name: "Osu & Oxford Street", description: "Osu, Ring Road East, and coastal commercial area", delivery_fee: 15.0, is_active: true },
    { id: 3, name: "Airport Residential Area", description: "Airport Residential, Kotoka International Airport, and environs", delivery_fee: 20.0, is_active: true },
    { id: 4, name: "Cantonments & Labone", description: "Cantonments embassies district, Labone, and South La", delivery_fee: 20.0, is_active: true },
    { id: 5, name: "East Legon & Shiashie", description: "East Legon residential area, American House, and Shiashie", delivery_fee: 25.0, is_active: true },
    { id: 6, name: "Dzorwulu & Roman Ridge", description: "Dzorwulu, Roman Ridge, and Abelemkpe", delivery_fee: 20.0, is_active: true },
  ],

  seatingAreas: [
    { id: 1, name: "Main Dining Hall", capacity: 48, description: "Warm copper-lit interior dining room overlooking the open pass.", is_active: true },
    { id: 2, name: "Garden Courtyard Terrace", capacity: 28, description: "Breezy open-air terrace framed by tropical palms.", is_active: true },
    { id: 3, name: "Private Tasting Lounge", capacity: 16, description: "Acoustic private dining suite for executive dinners and celebrations.", is_active: true },
  ],

  tables: [
    { id: 1, table_number: "T1", capacity: 2, seating_area_id: 1, seating_area_name: "Main Dining Hall", status: "available", qr_token: "tbl-t1-demo" },
    { id: 2, table_number: "T2", capacity: 4, seating_area_id: 1, seating_area_name: "Main Dining Hall", status: "available", qr_token: "tbl-t2-demo" },
    { id: 3, table_number: "T4", capacity: 4, seating_area_id: 1, seating_area_name: "Main Dining Hall", status: "occupied", qr_token: "tbl-t4-demo" },
    { id: 4, table_number: "G1", capacity: 6, seating_area_id: 2, seating_area_name: "Garden Courtyard Terrace", status: "available", qr_token: "tbl-g1-demo" },
    { id: 5, table_number: "P1", capacity: 12, seating_area_id: 3, seating_area_name: "Private Tasting Lounge", status: "reserved", qr_token: "tbl-p1-demo" },
  ],

  reservationCategories: [
    { code: "table", name: "Table reservation", description: "Reserve one or more tables in the dining room.", pricing_mode: "quote", deposit_percentage: "0.00", requires_approval: false, display_order: 1 },
    { code: "seating_area", name: "Seating area booking", description: "Reserve a designated area of the restaurant.", pricing_mode: "quote", deposit_percentage: "0.00", requires_approval: false, display_order: 2 },
    { code: "whole_venue", name: "Whole venue booking", description: "Exclusive use of the restaurant, including multi-day events.", pricing_mode: "quote", deposit_percentage: "0.00", requires_approval: true, display_order: 3 },
  ],

  orders: [
    {
      id: 1,
      order_number: "SD-20261201-101",
      order_type: "delivery",
      status: "preparing",
      payment_status: "paid",
      payment_method: "paystack",
      customer_id: 1,
      customer_name: "Ama Mensah",
      customer_phone: "+233244000001",
      customer_email: "ama@example.com",
      delivery_zone_id: 2,
      delivery_zone_name: "Osu & Oxford Street",
      delivery_address: "14 Lokko Street, Osu, Accra",
      delivery_fee: 15,
      subtotal: 270,
      total_amount: 285,
      notes: "Extra green pepper sauce on the side please.",
      items: [
        { id: 1, menu_item_id: 3, name: "Signature Smoky Party Jollof & Charcoal Chicken", quantity: 2, unit_price: 135, line_total: 270 },
      ],
      created_at: new Date(Date.now() - 42 * 60_000).toISOString(),
      updated_at: new Date(Date.now() - 12 * 60_000).toISOString(),
    },
    {
      id: 2,
      order_number: "SD-20261201-102",
      order_type: "dine_in",
      status: "confirmed",
      payment_status: "pending",
      payment_method: "pay_at_table",
      customer_id: null,
      customer_name: "Table T4 Guest",
      customer_phone: "+233201112233",
      table_number: "T4",
      delivery_fee: 0,
      subtotal: 220,
      total_amount: 220,
      items: [
        { id: 2, menu_item_id: 6, name: "Whole Grilled Volta Tilapia & Banku", quantity: 1, unit_price: 185, line_total: 185 },
        { id: 3, menu_item_id: 10, name: "Spiced Hibiscus Sobolo Cooler", quantity: 1, unit_price: 35, line_total: 35 },
      ],
      created_at: new Date(Date.now() - 18 * 60_000).toISOString(),
      updated_at: new Date(Date.now() - 15 * 60_000).toISOString(),
    },
  ] as OrderRecord[],

  reservations: [
    {
      id: 1,
      reference: "RES-2026-4081",
      category_code: "table",
      category_name: "Table reservation",
      customer_id: 1,
      customer_name: "Ama Mensah",
      customer_email: "ama@example.com",
      customer_phone: "+233244000001",
      party_size: 4,
      starts_at: new Date(Date.now() + 24 * 3600_000).toISOString(),
      ends_at: new Date(Date.now() + 26 * 3600_000).toISOString(),
      status: "confirmed",
      seating_area_name: "Main Dining Hall",
      table_numbers: ["T2"],
      special_requests: "Anniversary dessert plate if possible.",
      deposit_amount: "0.00",
      created_at: new Date(Date.now() - 86400_000).toISOString(),
    },
  ] as ReservationRecord[],

  cateringRequests: [
    {
      id: 1,
      reference: "CAT-2026-8810",
      customer_id: 2,
      contact_name: "Kwabena Boateng",
      contact_email: "kwabena@goldcoastventures.gh",
      contact_phone: "+233244000002",
      event_type: "Corporate Annual Summit",
      event_date: new Date(Date.now() + 14 * 86400_000).toISOString().slice(0, 10),
      guest_count: 120,
      venue_address: "Kempinski Gold Coast Conference Hall, Accra",
      service_style: "Buffet & Chafing Service",
      budget_estimate: "18500.00",
      status: "quoted",
      notes: "Include vegetarian red-red option and bottled sobolo.",
      created_at: new Date(Date.now() - 3 * 86400_000).toISOString(),
    },
  ] as CateringRequestRecord[],

  chatAvailability: {
    enabled: true,
    accepting: true,
    message: "Our hospitality team is online and happy to assist you.",
  },

  chatConversations: [] as ChatConversationRecord[],

  contactMessages: [] as Array<{ id: number; name: string; email: string; phone?: string; subject: string; message: string; created_at: string }>,

  customerAddresses: [
    { id: 1, customer_id: 1, label: "Home (Osu)", delivery_zone_id: 2, zone_name: "Osu & Oxford Street", address_line: "14 Lokko Street, Osu, Accra", instructions: "Black gate opposite the gallery", is_default: true },
    { id: 2, customer_id: 1, label: "Office (Airport City)", delivery_zone_id: 3, zone_name: "Airport Residential Area", address_line: "4th Floor, Liberation Tower, Airport City", instructions: "Leave with reception", is_default: false },
  ],

  customerNotifications: [
    { id: 1, customer_id: 1, title: "Order SD-20261201-101 is being prepared", body: "Chef Kwame has started preparing your Smoky Party Jollof & Charcoal Chicken.", category: "order", read_at: null, created_at: new Date(Date.now() - 12 * 60_000).toISOString() },
    { id: 2, customer_id: 1, title: "Reservation RES-2026-4081 confirmed", body: "We look forward to welcoming your party of 4 in the Main Dining Hall.", category: "reservation", read_at: nowIso(), created_at: new Date(Date.now() - 86400_000).toISOString() },
  ],

  customerFeedback: [
    { id: 1, customer_id: 1, rating: 5, category: "Food Quality", comment: "The smoky jollof and green shito were extraordinary as always.", status: "reviewed", created_at: new Date(Date.now() - 5 * 86400_000).toISOString() },
  ],

  paymentGateways: [
    { id: 1, provider: "paystack", display_name: "Paystack (Card & Mobile Money)", public_key: "pk_test_special_delicacies", secret_key_configured: true, webhook_secret_configured: true, configuration: { collection_account_number: "SD-ACCRA-01" }, is_enabled: true, is_default: true },
    { id: 2, provider: "hubtel", display_name: "Hubtel Mobile Money", public_key: "hubtel_merchant_sd", secret_key_configured: true, webhook_secret_configured: false, configuration: { collection_account_number: "0244000001" }, is_enabled: true, is_default: false },
  ],

  crmCategories: [
    { id: 1, name: "Individual", slug: "individual", description: "Standard individual diner", customer_count: 1 },
    { id: 2, name: "VIP", slug: "vip", description: "Frequent dining & priority guests", customer_count: 1 },
    { id: 3, name: "Corporate", slug: "corporate", description: "Corporate meal programme accounts", customer_count: 1 },
    { id: 4, name: "School", slug: "school", description: "School meal & nutrition partners", customer_count: 0 },
  ],

  crmNotes: {
    1: [{ id: 1, body: "Prefers corner booth in Main Dining Hall and chilled Sobolo on arrival.", author_name: "Restaurant Super Admin", created_at: new Date(Date.now() - 7 * 86400_000).toISOString() }],
  } as Record<number, Array<{ id: number; body: string; author_name: string; created_at: string }>>,

  tokens: new Map<string, { kind: "staff" | "customer"; userId: number }>(),
};
