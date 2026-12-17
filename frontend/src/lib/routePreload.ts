/**
 * Route and first-page preloading for the staff workspace.
 *
 * The router already code-splits every page with `lazy()`. This registry names
 * the same modules so a navigation can start fetching the page before the
 * click lands, and the small data map warms the first page a screen asks for.
 *
 * Two rules keep this safe:
 *  - only routes the user may already open are preloaded (the caller passes the
 *    authorised navigation), and
 *  - only the first page of a list is prefetched, through the shared cached GET
 *    client, so no record is downloaded outside the user's permission scope.
 */

import { cachedGet } from "./api";

type ModuleLoader = () => Promise<unknown>;

const ROUTE_MODULES: Record<string, ModuleLoader> = {
  "/": () => import("@/pages/public/HomePage"),
  "/reservations": () => import("@/pages/public/ReservationsPage"),
  "/admin": () => import("@/pages/admin/AdminDashboardPage"),
  "/admin/orders": () => import("@/pages/admin/AdminOrdersPage"),
  "/admin/commercial-documents": () => import("@/pages/admin/AdminCommercialDocumentsPage"),
  "/admin/waiter": () => import("@/pages/admin/WaiterDashboard"),
  "/admin/kitchen": () => import("@/pages/admin/KitchenDashboard"),
  "/admin/kitchen-display": () => import("@/pages/admin/AdminKitchenDisplayPage"),
  "/admin/production": () => import("@/pages/admin/AdminProductionPage"),
  "/admin/production/packaging": () => import("@/pages/admin/AdminPackagingPage"),
  "/admin/production/dispatch": () => import("@/pages/admin/AdminDispatchPage"),
  "/admin/recipes": () => import("@/pages/admin/AdminRecipesPage"),
  "/admin/ingredient-requirements": () => import("@/pages/admin/AdminIngredientRequirementsPage"),
  "/admin/production-ingredient-issues": () => import("@/pages/admin/AdminProductionIssuesPage"),
  "/admin/categories": () => import("@/pages/admin/AdminCategoriesPage"),
  "/admin/items": () => import("@/pages/admin/AdminMenuItemsPage"),
  "/admin/tables": () => import("@/pages/admin/AdminTablesPage"),
  "/admin/qr-codes": () => import("@/pages/admin/AdminQrCodesPage"),
  "/admin/delivery": () => import("@/pages/admin/DeliveryDashboard"),
  "/admin/delivery/fleet": () => import("@/pages/admin/AdminFleetPage"),
  "/admin/delivery/dispatch": () => import("@/pages/admin/AdminDispatchCentrePage"),
  "/admin/delivery/operations": () => import("@/pages/admin/AdminDeliveryOperationsPage"),
  "/admin/delivery-zones": () => import("@/pages/admin/AdminDeliveryZonesPage"),
  "/admin/my-deliveries": () => import("@/pages/admin/DriverWorkspacePage"),
  "/admin/reservations": () => import("@/pages/admin/AdminReservationsPage"),
  "/admin/seating-areas": () => import("@/pages/admin/AdminSeatingAreasPage"),
  "/admin/catering": () => import("@/pages/admin/AdminCateringPage"),
  "/admin/catering/production": () => import("@/pages/admin/AdminCateringProductionPage"),
  "/admin/weekly-menus": () => import("@/pages/admin/AdminWeeklyMenusPage"),
  "/admin/corporate-orders": () => import("@/pages/admin/AdminCorporateOrdersPage"),
  "/admin/contracts": () => import("@/pages/admin/AdminContractsPage"),
  "/admin/recurring-meals": () => import("@/pages/admin/AdminRecurringMealsPage"),
  "/admin/schools": () => import("@/pages/admin/AdminSchoolsPage"),
  "/admin/school-orders": () => import("@/pages/admin/AdminSchoolOrdersPage"),
  "/admin/school-orders/production": () => import("@/pages/admin/AdminSchoolProductionPage"),
  "/admin/inventory": () => import("@/pages/admin/AdminInventoryPage"),
  "/admin/inventory/items": () => import("@/pages/admin/AdminStockItemsPage"),
  "/admin/inventory/operations": () => import("@/pages/admin/AdminStockOperationsPage"),
  "/admin/inventory/counts": () => import("@/pages/admin/AdminStockCountsPage"),
  "/admin/inventory/reports": () => import("@/pages/admin/AdminInventoryReportsPage"),
  "/admin/suppliers": () => import("@/pages/admin/AdminSuppliersPage"),
  "/admin/procurement/requisitions": () => import("@/pages/admin/AdminPurchaseRequisitionsPage"),
  "/admin/procurement/orders": () => import("@/pages/admin/AdminPurchaseOrdersPage"),
  "/admin/procurement/reports": () => import("@/pages/admin/AdminProcurementReportsPage"),
  "/admin/financials": () => import("@/pages/admin/AdminFinancialsPage"),
  "/admin/financials/management": () => import("@/pages/admin/AdminFinancialManagementPage"),
  "/admin/financials/receivables": () => import("@/pages/admin/AdminReceivablesPage"),
  "/admin/financials/payables": () => import("@/pages/admin/AdminPayablesPage"),
  "/admin/financials/categories": () => import("@/pages/admin/AdminFinancialCategoriesPage"),
  "/admin/financials/credit-limits": () => import("@/pages/admin/AdminCreditLimitsPage"),
  "/admin/financials/cost-centres": () => import("@/pages/admin/AdminCostCentresPage"),
  "/admin/financials/operational-summary": () => import("@/pages/admin/AdminOperationalSummaryPage"),
  "/admin/payment-allocations": () => import("@/pages/admin/AdminPaymentAllocationsPage"),
  "/admin/customer-credit": () => import("@/pages/admin/AdminCustomerCreditPage"),
  "/admin/refunds": () => import("@/pages/admin/AdminRefundsPage"),
  "/admin/credit-notes": () => import("@/pages/admin/AdminCreditNotesPage"),
  "/admin/credit-reversals": () => import("@/pages/admin/AdminCreditReversalsPage"),
  "/admin/reports": () => import("@/pages/admin/AdminReportsPage"),
  "/admin/customers": () => import("@/pages/admin/AdminCustomersPage"),
  "/admin/chat": () => import("@/pages/admin/AdminChatPage"),
  "/admin/chat/settings": () => import("@/pages/admin/AdminChatSettingsPage"),
  "/admin/customer-feedback": () => import("@/pages/admin/AdminFeedbackPage"),
  "/admin/crm": () => import("@/pages/admin/AdminCrmPage"),
  "/admin/loyalty": () => import("@/pages/admin/AdminLoyaltyPage"),
  "/admin/vouchers": () => import("@/pages/admin/AdminVouchersPage"),
  "/admin/marketing": () => import("@/pages/admin/AdminMarketingPage"),
  "/admin/intelligence": () => import("@/pages/admin/AdminIntelligenceDashboardPage"),
  "/admin/intelligence/ingredient-forecast": () => import("@/pages/admin/AdminIngredientForecastPage"),
  "/admin/intelligence/production-forecast": () => import("@/pages/admin/AdminProductionForecastPage"),
  "/admin/intelligence/purchasing-suggestions": () => import("@/pages/admin/AdminPurchasingSuggestionsPage"),
  "/admin/intelligence/menu-planning": () => import("@/pages/admin/AdminMenuPlanningPage"),
  "/admin/intelligence/sales": () => import("@/pages/admin/AdminSalesInsightPage"),
  "/admin/intelligence/reservations": () => import("@/pages/admin/AdminReservationTrendsPage"),
  "/admin/intelligence/anomalies": () => import("@/pages/admin/AdminAnomaliesPage"),
  "/admin/intelligence/assistant": () => import("@/pages/admin/AdminIntelligenceAssistantPage"),
  "/admin/intelligence/culinary": () => import("@/pages/admin/AdminCulinaryIntelligencePage"),
  "/admin/staff": () => import("@/pages/admin/AdminStaffPage"),
  "/admin/roles": () => import("@/pages/admin/AdminRolesPage"),
  "/admin/content": () => import("@/pages/admin/AdminContentPage"),
  "/admin/audit-logs": () => import("@/pages/admin/AdminAuditLogsPage"),
  "/admin/settings": () => import("@/pages/admin/AdminSettingsPage"),
  "/admin/notifications": () => import("@/pages/admin/AdminNotificationsPage"),
  "/admin/profile": () => import("@/pages/admin/AdminProfilePage"),
  "/admin/profile/security": () => import("@/pages/admin/AdminProfileSecurityPage"),
  "/admin/security": () => import("@/pages/admin/AdminSecurityPage"),
  "/account/security": () => import("@/pages/customer/CustomerSecurityPage"),
  "/account": () => import("@/pages/customer/CustomerAccountPage"),
  "/account/notifications": () => import("@/pages/customer/NotificationCentrePage"),
  "/account/reservations": () => import("@/pages/customer/CustomerReservationsPage"),
  "/account/documents": () => import("@/pages/customer/CustomerDocumentsPage"),
  "/account/payments": () => import("@/pages/customer/CustomerPaymentsPage"),
  "/account/deposits": () => import("@/pages/customer/CustomerDepositsPage"),
  "/account/addresses": () => import("@/pages/customer/CustomerAddressesPage"),
  "/account/loyalty": () => import("@/pages/customer/CustomerLoyaltyPage"),
  "/account/feedback": () => import("@/pages/customer/CustomerFeedbackPage"),
  "/account/marketing": () => import("@/pages/customer/CustomerMarketingPage"),
  "/account/catering": () => import("@/pages/customer/CustomerCateringPage"),
  "/account/corporate": () => import("@/pages/customer/CorporateDashboardPage"),
  "/account/schools": () => import("@/pages/customer/SchoolDashboardPage"),
  "/account/organisations": () => import("@/pages/customer/OrganisationsPage"),
};

/**
 * The first page each screen asks for. Only list endpoints with their default
 * page size appear here; detail screens load the record the user opens.
 */
const ROUTE_DATA: Record<string, { url: string; ttlMs?: number }> = {
  "/admin": { url: "/admin/dashboard/stats?period=today", ttlMs: 20_000 },
  "/admin/orders": { url: "/admin/orders?page=1&per_page=20", ttlMs: 10_000 },
  "/admin/reservations": { url: "/admin/reservations?page=1", ttlMs: 10_000 },
  "/admin/customers": { url: "/admin/customers?page=1", ttlMs: 20_000 },
  "/admin/financials": { url: "/admin/financials/snapshot", ttlMs: 20_000 },
  "/admin/categories": { url: "/admin/menu/categories", ttlMs: 60_000 },
  "/admin/items": { url: "/admin/menu/items?page=1", ttlMs: 60_000 },
  "/admin/menu-overview": { url: "/admin/menu/overview", ttlMs: 60_000 },
  "/admin/delivery-zones": { url: "/admin/delivery-zones", ttlMs: 60_000 },
  "/admin/notifications": { url: "/admin/notifications?per_page=20&page=1", ttlMs: 10_000 },
  "/admin/intelligence": { url: "/admin/intelligence/dashboard", ttlMs: 30_000 },
  "/admin/intelligence/culinary": { url: "/admin/intelligence/culinary/context", ttlMs: 60_000 },
  "/account/notifications": { url: "/customer/notifications?per_page=20", ttlMs: 10_000 },
};

const loadedModules = new Set<string>();
const pendingData = new Set<string>();

/**
 * Start fetching a page's code and resolve once it is available. Safe to call
 * repeatedly; failures stay silent. The branded loader awaits this so the
 * destination component is ready before the loader hides.
 */
export function preloadRouteAsync(path: string): Promise<void> {
  const loader = ROUTE_MODULES[path];
  if (!loader || loadedModules.has(path)) return Promise.resolve();

  loadedModules.add(path);
  return loader()
    .then(() => undefined)
    .catch(() => {
      // A failed preload only means the click loads it the normal way.
      loadedModules.delete(path);
    });
}

/** Start fetching a page's code. Safe to call repeatedly; failures stay silent. */
export function preloadRoute(path: string): void {
  void preloadRouteAsync(path);
}

/** Warm the first page of data a screen needs, through the shared cached GET client. */
export function prefetchRouteData(path: string): void {
  const entry = ROUTE_DATA[path];
  if (!entry || pendingData.has(path)) return;

  pendingData.add(path);
  void cachedGet(entry.url, entry.ttlMs ?? 15_000).catch(() => {
    pendingData.delete(path);
  });
}

/** Warm both the code and the data for a destination the user is likely to open. */
export function preloadDestination(path: string): void {
  preloadRoute(path);
  prefetchRouteData(path);
}

/**
 * Preload the routes a staff member may actually open, in idle time, starting
 * with the destinations they are most likely to use first.
 */
export function preloadAuthorisedRoutes(paths: readonly string[], limit = 12): void {
  const targets = paths.filter((path) => path in ROUTE_MODULES).slice(0, limit);
  if (targets.length === 0) return;

  const run = () => {
    targets.forEach((path, index) => {
      window.setTimeout(() => preloadDestination(path), index * 60);
    });
  };

  const idle = (window as Window & { requestIdleCallback?: (cb: () => void, options?: { timeout: number }) => number })
    .requestIdleCallback;

  if (idle) idle(run, { timeout: 2000 });
  else window.setTimeout(run, 400);
}
