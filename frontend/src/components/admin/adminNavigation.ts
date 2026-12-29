import type { ElementType } from "react";
import {
  LayoutDashboard,
  FolderTree,
  Utensils,
  Table2,
  QrCode,
  ChefHat,
  ClipboardList,
  MonitorPlay,
  Truck,
  MapPin,
  Users,
  ShoppingBag,
  Globe,
  History,
  WalletCards,
  MessageCircle,
  Contact,
  FileText,
  RotateCcw,
  FileMinus,
  Undo2,
  CalendarDays,
  Building2,
  School,
  Package,
  Factory,
  BarChart3,
  Coins,
  Megaphone,
  MessageSquareHeart,
  Ticket,
  Boxes,
  ClipboardCheck,
  ShoppingCart,
  ArrowLeftRight,
  PackageCheck,
  ContactRound,
  Layers,
  Receipt,
  Wallet,
  CreditCard,
  Landmark,
  PieChart,
  Brain,
  TrendingUp,
  AlertTriangle,
  Sparkles,
  ShieldCheck,
  Rocket,
} from "lucide-react";
import type { AuthUser } from "@/types/api";
import { getStaffSecurityVisibility, hasAnyPermission } from "@/lib/permissionAccess";
import { deploymentAvailable } from "@/lib/deploymentVisibility";

export interface NavItem {
  label: string;
  to: string;
  icon: ElementType;
  end?: boolean;
}

export interface NavSection {
  heading: string;
  items: NavItem[];
}

/**
 * The administrative sidebar, grouped by functional area rather than by the
 * phase that introduced each module. Every entry keeps its original route and
 * its original permission gate: regrouping never widens access, and a link is
 * only ever rendered when the user already holds the capability behind it.
 *
 * Account-level destinations (My Profile, Restaurant Settings, Reverb Monitor,
 * Log out) live in the header profile menu, not here.
 */
export function getNavSections(
  user: AuthUser | null | undefined,
  options: { deploymentEnabled?: boolean } = {},
): NavSection[] {
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  const userPermissions = user?.permissions ?? [];
  const allowed = (permissions: string[]) => hasAnyPermission(userPermissions, permissions, user?.roles);

  const sections: NavSection[] = [];

  // ── Overview ───────────────────────────────────────────────────────────────
  sections.push({
    heading: "Overview",
    items: [{ label: "Dashboard", to: "/admin", icon: LayoutDashboard, end: true }],
  });

  // ── Sales & Orders ─────────────────────────────────────────────────────────
  const salesItems: NavItem[] = [];
  if (isSuperAdmin || userPermissions.includes("orders.view")) {
    salesItems.push({ label: "Order Oversight", to: "/admin/orders", icon: ShoppingBag });
  }
  if (allowed(["commercial_documents.view", "commercial_documents.manage"])) {
    salesItems.push({ label: "Quotations & Invoices", to: "/admin/commercial-documents", icon: FileText });
  }
  if (salesItems.length > 0) sections.push({ heading: "Sales & Orders", items: salesItems });

  // ── Restaurant Operations ──────────────────────────────────────────────────
  // The floor and kitchen workspaces, the production lanes they feed, and the
  // menu and table catalogue they are built from.
  const restaurantItems: NavItem[] = [];
  if (isSuperAdmin || allowed(["orders.confirm", "orders.deliver", "orders.complete"])) {
    restaurantItems.push({ label: "Waiter Dashboard", to: "/admin/waiter", icon: ClipboardList });
  }
  if (isSuperAdmin || allowed(["orders.prepare", "orders.ready"])) {
    restaurantItems.push({ label: "Kitchen Dashboard", to: "/admin/kitchen", icon: ChefHat });
  }
  if (isSuperAdmin || userPermissions.includes("kitchen.view")) {
    restaurantItems.push({ label: "Kitchen Display", to: "/admin/kitchen-display", icon: MonitorPlay });
  }
  if (allowed(["production.view"])) {
    restaurantItems.push({ label: "Production Queue", to: "/admin/production", icon: Factory, end: true });
  }
  if (allowed(["production.packaging.view"])) {
    restaurantItems.push({ label: "Packaging & Labels", to: "/admin/production/packaging", icon: Package });
  }
  if (allowed(["recipes.view"])) {
    restaurantItems.push({ label: "Recipes", to: "/admin/recipes", icon: ChefHat, end: true });
  }
  if (allowed(["ingredient_requirements.view"])) {
    restaurantItems.push({ label: "Ingredient Requirements", to: "/admin/ingredient-requirements", icon: ClipboardList });
  }
  if (allowed(["production_ingredients.view"])) {
    restaurantItems.push({ label: "Ingredient Issues", to: "/admin/production-ingredient-issues", icon: Package });
  }
  if (isSuperAdmin || allowed(["menu.categories.view", "menu.categories.create", "menu.manage"])) {
    restaurantItems.push({ label: "Menu Categories", to: "/admin/categories", icon: FolderTree });
  }
  if (isSuperAdmin || allowed(["menu.items.view", "menu.items.create", "menu.manage"])) {
    restaurantItems.push({ label: "Menu Items", to: "/admin/items", icon: Utensils });
  }
  if (isSuperAdmin || allowed(["tables.view", "tables.create", "tables.manage"])) {
    restaurantItems.push({ label: "Tables", to: "/admin/tables", icon: Table2 });
  }
  if (isSuperAdmin || allowed(["tables.qr.view", "tables.qr.generate", "tables.manage"])) {
    restaurantItems.push({ label: "QR Codes", to: "/admin/qr-codes", icon: QrCode });
  }
  if (restaurantItems.length > 0) sections.push({ heading: "Restaurant Operations", items: restaurantItems });

  // ── Delivery Operations ────────────────────────────────────────────────────
  const deliveryItems: NavItem[] = [];
  if (isSuperAdmin || allowed(["delivery.orders.view", "delivery.orders.dispatch"])) {
    deliveryItems.push({ label: "Delivery Dashboard", to: "/admin/delivery", icon: Truck });
  }
  if (allowed(["delivery.dispatch.view"])) {
    deliveryItems.push({ label: "Delivery Dispatch", to: "/admin/production/dispatch", icon: Truck });
  }
  if (allowed(["delivery.dispatch.view", "deliveries.view"])) {
    deliveryItems.push({ label: "Dispatch Centre", to: "/admin/delivery/dispatch", icon: Truck });
  }
  if (allowed(["fleet.view"])) {
    deliveryItems.push({ label: "Delivery Fleet", to: "/admin/delivery/fleet", icon: Truck });
  }
  if (allowed(["reports.delivery.view", "deliveries.view"])) {
    deliveryItems.push({ label: "Delivery Report", to: "/admin/delivery/operations", icon: BarChart3 });
  }
  if (isSuperAdmin || allowed(["delivery_zones.view", "delivery_zones.manage"])) {
    deliveryItems.push({ label: "Delivery Zones", to: "/admin/delivery-zones", icon: MapPin });
  }
  if (isSuperAdmin || userPermissions.includes("driver.deliveries.view_own")) {
    deliveryItems.push({ label: "My Deliveries", to: "/admin/my-deliveries", icon: Truck });
  }
  if (deliveryItems.length > 0) sections.push({ heading: "Delivery Operations", items: deliveryItems });

  // ── Reservations & Catering ────────────────────────────────────────────────
  // Everything booked ahead of service: the reservation workspace, the catering
  // pipeline and the contracted meal services.
  const bookingItems: NavItem[] = [];
  if (allowed(["reservations.view", "reservations.manage", "reservations.approve"])) {
    bookingItems.push({ label: "Reservations", to: "/admin/reservations", icon: CalendarDays });
  }
  if (allowed(["reservations.resources.manage", "reservations.view"])) {
    bookingItems.push({ label: "Seating Areas", to: "/admin/seating-areas", icon: MapPin });
  }
  if (allowed(["catering.requests.view", "catering.quotations.manage", "catering.orders.view", "catering.orders.confirm"])) {
    bookingItems.push({ label: "Catering Requests", to: "/admin/catering", icon: ClipboardList });
  }
  if (allowed(["catering.production.view", "catering.fulfilment.manage"])) {
    bookingItems.push({ label: "Catering Production", to: "/admin/catering/production", icon: ChefHat });
  }
  if (allowed(["weekly_menus.view", "weekly_menus.manage"])) {
    bookingItems.push({ label: "Weekly Menus", to: "/admin/weekly-menus", icon: CalendarDays });
  }
  if (allowed(["corporate_orders.view", "corporate_orders.manage", "corporate_orders.approve"])) {
    bookingItems.push({ label: "Corporate Orders", to: "/admin/corporate-orders", icon: Building2 });
  }
  if (allowed(["contracts.view"])) {
    bookingItems.push({ label: "Service Contracts", to: "/admin/contracts", icon: FileText });
  }
  if (allowed(["recurring_meals.view"])) {
    bookingItems.push({ label: "Recurring Meals", to: "/admin/recurring-meals", icon: CalendarDays });
  }
  if (allowed(["school_accounts.view", "school_accounts.manage"])) {
    bookingItems.push({ label: "School Accounts", to: "/admin/schools", icon: School });
  }
  if (allowed(["school_orders.view", "school_orders.manage", "school_orders.approve"])) {
    bookingItems.push({ label: "School Orders", to: "/admin/school-orders", icon: ClipboardList });
  }
  if (allowed(["school_orders.production.view"])) {
    bookingItems.push({ label: "School Production", to: "/admin/school-orders/production", icon: ChefHat });
  }
  if (bookingItems.length > 0) sections.push({ heading: "Reservations & Catering", items: bookingItems });

  // ── Inventory & Procurement ────────────────────────────────────────────────
  const inventoryItems: NavItem[] = [];
  if (allowed(["inventory.view"])) {
    inventoryItems.push({ label: "Inventory", to: "/admin/inventory", icon: Boxes, end: true });
    inventoryItems.push({ label: "Stock Items", to: "/admin/inventory/items", icon: ClipboardList });
    inventoryItems.push({ label: "Stock Operations", to: "/admin/inventory/operations", icon: ArrowLeftRight });
    inventoryItems.push({ label: "Stock Counts", to: "/admin/inventory/counts", icon: ClipboardCheck });
  }
  if (allowed(["inventory.view_reports"])) {
    inventoryItems.push({ label: "Inventory Reports", to: "/admin/inventory/reports", icon: BarChart3 });
  }
  if (allowed(["suppliers.view"])) {
    inventoryItems.push({ label: "Suppliers", to: "/admin/suppliers", icon: ContactRound });
  }
  if (allowed(["procurement.view"])) {
    inventoryItems.push({ label: "Requisitions", to: "/admin/procurement/requisitions", icon: FileText });
    inventoryItems.push({ label: "Purchase Orders", to: "/admin/procurement/orders", icon: ShoppingCart });
  }
  if (allowed(["procurement.view_reports"])) {
    inventoryItems.push({ label: "Procurement Reports", to: "/admin/procurement/reports", icon: PackageCheck });
  }
  if (inventoryItems.length > 0) sections.push({ heading: "Inventory & Procurement", items: inventoryItems });

  // ── Financial Management ───────────────────────────────────────────────────
  const financeItems: NavItem[] = [];
  if (isSuperAdmin || userPermissions.includes("financials.view")) {
    financeItems.push({ label: "Financial Dashboard", to: "/admin/financials", icon: WalletCards });
  }
  // Phase 25: financial management records. Each item appears only for the
  // capability it needs, so a user with receivables access never sees payables.
  const phase25ViewPermissions = [
    "financials.categories.view", "financials.receivables.view", "financials.payables.view",
    "financials.credit_limits.view", "financials.credit_limits.set", "financials.cost_centres.view",
    "financials.operational_summary.view",
  ];
  if (allowed(phase25ViewPermissions)) {
    financeItems.push({ label: "Financial Overview", to: "/admin/financials/management", icon: Layers });
  }
  if (allowed(["financials.receivables.view"])) {
    financeItems.push({ label: "Receivables", to: "/admin/financials/receivables", icon: Receipt });
  }
  if (allowed(["financials.payables.view"])) {
    financeItems.push({ label: "Payables", to: "/admin/financials/payables", icon: Wallet });
  }
  if (allowed(["financials.categories.view"])) {
    financeItems.push({ label: "Financial Categories", to: "/admin/financials/categories", icon: Layers });
  }
  if (allowed(["financials.credit_limits.view", "financials.credit_limits.set"])) {
    financeItems.push({ label: "Credit Limits", to: "/admin/financials/credit-limits", icon: CreditCard });
  }
  if (allowed(["financials.cost_centres.view"])) {
    financeItems.push({ label: "Cost Centres", to: "/admin/financials/cost-centres", icon: Landmark });
  }
  if (allowed(["financials.operational_summary.view"])) {
    financeItems.push({ label: "Operational Summary", to: "/admin/financials/operational-summary", icon: PieChart });
  }
  if (allowed(["financials.allocations.view", "financials.allocations.manage"])) {
    financeItems.push({ label: "Payment Allocations", to: "/admin/payment-allocations", icon: WalletCards });
  }
  if (allowed(["financials.deposits.view", "financials.deposits.manage", "financials.customer_credit.view", "financials.customer_credit.manage"])) {
    financeItems.push({ label: "Deposits & Credit", to: "/admin/customer-credit", icon: WalletCards });
  }
  if (allowed(["financials.refunds.view", "financials.refunds.initiate", "financials.refunds.approve"])) {
    financeItems.push({ label: "Refunds", to: "/admin/refunds", icon: RotateCcw });
  }
  if (allowed(["financials.credit_notes.view", "financials.credit_notes.create", "financials.credit_notes.approve"])) {
    financeItems.push({ label: "Credit Notes", to: "/admin/credit-notes", icon: FileMinus });
  }
  if (allowed(["financials.credit_reversals.view", "financials.credit_reversals.initiate", "financials.credit_reversals.approve"])) {
    financeItems.push({ label: "Credit Reversals", to: "/admin/credit-reversals", icon: Undo2 });
  }
  // Phase 19: management reporting. A single entry; the page shows only the
  // report tabs the user's reporting permissions allow.
  if (isSuperAdmin || userPermissions.some((permission) => permission.startsWith("reports."))) {
    financeItems.push({ label: "Management Reports", to: "/admin/reports", icon: BarChart3 });
  }
  if (financeItems.length > 0) sections.push({ heading: "Financial Management", items: financeItems });

  // ── Customer Support ───────────────────────────────────────────────────────
  // The customer record and the support inbox. Each item appears only for the
  // capability it needs, so a customer administrator without chat access still
  // gets the section.
  const customerSupportItems: NavItem[] = [];
  if (allowed(["customers.view"])) {
    customerSupportItems.push({ label: "Customers", to: "/admin/customers", icon: Contact });
  }
  if (isSuperAdmin || allowed(["chat.view_assigned", "chat.view_all"])) {
    customerSupportItems.push({ label: "Live Chat Inbox", to: "/admin/chat", icon: MessageCircle });
    if (isSuperAdmin || userPermissions.includes("chat.manage_settings")) {
      customerSupportItems.push({ label: "Chat Availability", to: "/admin/chat/settings", icon: MessageCircle });
    }
  }
  if (allowed(["crm.view_feedback"])) {
    customerSupportItems.push({ label: "Customer Feedback", to: "/admin/customer-feedback", icon: MessageSquareHeart });
  }
  if (customerSupportItems.length > 0) sections.push({ heading: "Customer Support", items: customerSupportItems });

  // ── Customer Engagement ────────────────────────────────────────────────────
  // Phase 20: relationships, loyalty, vouchers and marketing. Each entry
  // follows its own permission, so ordinary staff never gain loyalty
  // configuration or campaign management implicitly.
  const engagementItems: NavItem[] = [];
  if (allowed(["crm.view"])) {
    engagementItems.push({ label: "CRM / Customers", to: "/admin/crm", icon: Contact });
  }
  if (allowed(["loyalty.view"])) {
    engagementItems.push({ label: "Loyalty Management", to: "/admin/loyalty", icon: Coins });
  }
  if (allowed(["marketing.view", "marketing.manage_vouchers"])) {
    engagementItems.push({ label: "Vouchers", to: "/admin/vouchers", icon: Ticket });
  }
  if (allowed(["marketing.view"])) {
    engagementItems.push({ label: "Marketing", to: "/admin/marketing", icon: Megaphone });
  }
  if (engagementItems.length > 0) sections.push({ heading: "Customer Engagement", items: engagementItems });

  // ── Intelligence ───────────────────────────────────────────────────────────
  // Phase 27: forecasting and business intelligence. Every entry needs its own
  // permission, so a manager sees only the intelligence areas they may open.
  const intelligenceItems: NavItem[] = [];
  if (allowed(["business_intelligence.dashboard.view"])) {
    intelligenceItems.push({ label: "Business Intelligence", to: "/admin/intelligence", icon: Brain });
  }
  if (allowed(["forecasting.ingredients.view"])) {
    intelligenceItems.push({ label: "Ingredient Forecast", to: "/admin/intelligence/ingredient-forecast", icon: Package });
  }
  if (allowed(["forecasting.production.view"])) {
    intelligenceItems.push({ label: "Production Forecast", to: "/admin/intelligence/production-forecast", icon: Factory });
  }
  if (allowed(["forecasting.purchasing.view"])) {
    intelligenceItems.push({ label: "Purchasing Suggestions", to: "/admin/intelligence/purchasing-suggestions", icon: ShoppingCart });
  }
  if (allowed(["forecasting.menu.view"])) {
    intelligenceItems.push({ label: "Menu Planning", to: "/admin/intelligence/menu-planning", icon: Utensils });
  }
  if (allowed(["business_intelligence.sales.view"])) {
    intelligenceItems.push({ label: "Sales Intelligence", to: "/admin/intelligence/sales", icon: TrendingUp });
  }
  if (allowed(["business_intelligence.reservations.view", "business_intelligence.events.view"])) {
    intelligenceItems.push({ label: "Reservation Trends", to: "/admin/intelligence/reservations", icon: CalendarDays });
  }
  if (allowed(["business_intelligence.anomalies.view"])) {
    intelligenceItems.push({ label: "Anomalies", to: "/admin/intelligence/anomalies", icon: AlertTriangle });
  }
  if (allowed(["business_intelligence.ai_assistant.use"])) {
    // The culinary workspace is its own Intelligence destination; it is not
    // part of Nourishing Rules or the management assistant.
    intelligenceItems.push({ label: "AI Culinary Intelligence", to: "/admin/intelligence/culinary", icon: ChefHat });
    intelligenceItems.push({ label: "Management Assistant", to: "/admin/intelligence/assistant", icon: Sparkles });
  }
  if (intelligenceItems.length > 0) sections.push({ heading: "Intelligence", items: intelligenceItems });

  // ── System Administration ──────────────────────────────────────────────────
  // Staff and role administration are separate capabilities; the content and
  // audit entries follow their own permissions. Restaurant Settings is an
  // account-level destination and lives in the header profile menu.
  const systemItems: NavItem[] = [];
  const staffSecurityVisibility = getStaffSecurityVisibility(userPermissions);
  if (staffSecurityVisibility.staffAccounts) {
    systemItems.push({ label: "Staff Accounts", to: "/admin/staff", icon: Users });
  }
  if (staffSecurityVisibility.rolesAndPermissions) {
    systemItems.push({ label: "Roles & Permissions", to: "/admin/roles", icon: ShieldCheck });
  }
  if (isSuperAdmin || userPermissions.includes("content.manage")) {
    systemItems.push({ label: "Website Content", to: "/admin/content", icon: Globe });
  }
  if (isSuperAdmin || userPermissions.includes("audit.view")) {
    systemItems.push({ label: "Audit Trail", to: "/admin/audit-logs", icon: History });
  }
  // Security monitoring is granted per role, never by default. The entry appears
  // for any of its view permissions; the page then shows only the tabs the
  // viewer may actually open.
  if (allowed([
    "security.login_activity.view",
    "security.alerts.view",
    "security.active_sessions.view",
    "security.devices.view",
  ])) {
    systemItems.push({ label: "Security Monitoring", to: "/admin/security", icon: ShieldCheck });
  }
  // Deployment management is only listed while an administrator has the
  // feature switched on; the page and its API enforce the same state.
  if (deploymentAvailable(options.deploymentEnabled, user?.roles)) {
    systemItems.push({ label: "Deployment", to: "/admin/deployment", icon: Rocket });
  }
  if (systemItems.length > 0) sections.push({ heading: "System Administration", items: systemItems });

  return sections;
}
