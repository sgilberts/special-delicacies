/**
 * Route module preloading.
 *
 * Every entry points at the same `import()` the router already uses, so the
 * bundler serves the chunk from cache instead of downloading it twice. A route
 * is only ever preloaded for a user who can already open it: callers pass the
 * links their navigation actually renders, which are permission-filtered.
 *
 * Nothing here changes authorisation — the route guard and the API still
 * enforce access; preloading only warms the module for a permitted page.
 */

type Loader = () => Promise<unknown>;

const ROUTE_MODULES: Record<string, Loader> = {
  // Public website
  "/": () => import("@/pages/public/HomePage"),
  "/about": () => import("@/pages/public/AboutPage"),
  "/menu": () => import("@/pages/public/MenuPage"),
  "/gallery": () => import("@/pages/public/GalleryPage"),
  "/contact": () => import("@/pages/public/ContactPage"),
  "/catering": () => import("@/pages/public/CateringRequestPage"),
  "/reservations": () => import("@/pages/public/ReservationsPage"),
  "/delivery": () => import("@/pages/public/DeliveryPage"),
  "/track-order": () => import("@/pages/public/OrderTrackingPage"),

  // Customer account
  "/account": () => import("@/pages/customer/CustomerAccountPage"),
  "/account/notifications": () => import("@/pages/customer/NotificationCentrePage"),
  "/account/organisations": () => import("@/pages/customer/OrganisationsPage"),
  "/account/documents": () => import("@/pages/customer/CustomerDocumentsPage"),
  "/account/payments": () => import("@/pages/customer/CustomerPaymentsPage"),
  "/account/reservations": () => import("@/pages/customer/CustomerReservationsPage"),
  "/account/catering": () => import("@/pages/customer/CustomerCateringPage"),
  "/account/corporate": () => import("@/pages/customer/CorporateDashboardPage"),
  "/account/schools": () => import("@/pages/customer/SchoolDashboardPage"),
  "/account/loyalty": () => import("@/pages/customer/CustomerLoyaltyPage"),
  "/account/feedback": () => import("@/pages/customer/CustomerFeedbackPage"),
  "/account/marketing": () => import("@/pages/customer/CustomerMarketingPage"),
  "/account/deposits": () => import("@/pages/customer/CustomerDepositsPage"),
  "/account/addresses": () => import("@/pages/customer/CustomerAddressesPage"),

  // Admin workspace
  "/admin": () => import("@/pages/admin/AdminDashboardPage"),
  "/admin/orders": () => import("@/pages/admin/AdminOrdersPage"),
  "/admin/notifications": () => import("@/pages/admin/AdminNotificationsPage"),
  "/admin/items": () => import("@/pages/admin/AdminMenuItemsPage"),
  "/admin/menu-overview": () => import("@/pages/admin/AdminMenuOverviewPage"),
  "/admin/categories": () => import("@/pages/admin/AdminCategoriesPage"),
  "/admin/tables": () => import("@/pages/admin/AdminTablesPage"),
  "/admin/seating-areas": () => import("@/pages/admin/AdminSeatingAreasPage"),
  "/admin/reservations": () => import("@/pages/admin/AdminReservationsPage"),
  "/admin/qr-codes": () => import("@/pages/admin/AdminQrCodesPage"),
  "/admin/waiter": () => import("@/pages/admin/WaiterDashboard"),
  "/admin/kitchen": () => import("@/pages/admin/KitchenDashboard"),
  "/admin/kitchen-display": () => import("@/pages/admin/AdminKitchenDisplayPage"),
  "/admin/reverb": () => import("@/pages/admin/AdminReverbPage"),
  "/admin/delivery": () => import("@/pages/admin/DeliveryDashboard"),
  "/admin/delivery-zones": () => import("@/pages/admin/AdminDeliveryZonesPage"),
  "/admin/staff": () => import("@/pages/admin/AdminStaffPage"),
  "/admin/roles": () => import("@/pages/admin/AdminRolesPage"),
  "/admin/settings": () => import("@/pages/admin/AdminSettingsPage"),
  "/admin/content": () => import("@/pages/admin/AdminContentPage"),
  "/admin/audit-logs": () => import("@/pages/admin/AdminAuditLogsPage"),
  "/admin/profile": () => import("@/pages/admin/AdminProfilePage"),
  "/admin/reports": () => import("@/pages/admin/AdminReportsPage"),
  "/admin/financials": () => import("@/pages/admin/AdminFinancialsPage"),
  "/admin/financials/management": () => import("@/pages/admin/AdminFinancialManagementPage"),
  "/admin/financials/categories": () => import("@/pages/admin/AdminFinancialCategoriesPage"),
  "/admin/financials/receivables": () => import("@/pages/admin/AdminReceivablesPage"),
  "/admin/financials/payables": () => import("@/pages/admin/AdminPayablesPage"),
  "/admin/financials/credit-limits": () => import("@/pages/admin/AdminCreditLimitsPage"),
  "/admin/financials/cost-centres": () => import("@/pages/admin/AdminCostCentresPage"),
  "/admin/financials/operational-summary": () => import("@/pages/admin/AdminOperationalSummaryPage"),
  "/admin/contracts": () => import("@/pages/admin/AdminContractsPage"),
  "/admin/recurring-meals": () => import("@/pages/admin/AdminRecurringMealsPage"),
  "/admin/payment-allocations": () => import("@/pages/admin/AdminPaymentAllocationsPage"),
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
  "/admin/customer-credit": () => import("@/pages/admin/AdminCustomerCreditPage"),
  "/admin/commercial-documents": () => import("@/pages/admin/AdminCommercialDocumentsPage"),
  "/admin/catering": () => import("@/pages/admin/AdminCateringPage"),
  "/admin/catering/production": () => import("@/pages/admin/AdminCateringProductionPage"),
  "/admin/weekly-menus": () => import("@/pages/admin/AdminWeeklyMenusPage"),
  "/admin/corporate-orders": () => import("@/pages/admin/AdminCorporateOrdersPage"),
  "/admin/schools": () => import("@/pages/admin/AdminSchoolsPage"),
  "/admin/school-orders": () => import("@/pages/admin/AdminSchoolOrdersPage"),
  "/admin/school-orders/production": () => import("@/pages/admin/AdminSchoolProductionPage"),
  "/admin/production": () => import("@/pages/admin/AdminProductionPage"),
  "/admin/production/packaging": () => import("@/pages/admin/AdminPackagingPage"),
  "/admin/production/dispatch": () => import("@/pages/admin/AdminDispatchPage"),
  "/admin/delivery/fleet": () => import("@/pages/admin/AdminFleetPage"),
  "/admin/delivery/dispatch": () => import("@/pages/admin/AdminDispatchCentrePage"),
  "/admin/delivery/operations": () => import("@/pages/admin/AdminDeliveryOperationsPage"),
  "/admin/my-deliveries": () => import("@/pages/admin/DriverWorkspacePage"),
  "/admin/inventory": () => import("@/pages/admin/AdminInventoryPage"),
  "/admin/inventory/items": () => import("@/pages/admin/AdminStockItemsPage"),
  "/admin/inventory/operations": () => import("@/pages/admin/AdminStockOperationsPage"),
  "/admin/inventory/counts": () => import("@/pages/admin/AdminStockCountsPage"),
  "/admin/inventory/reports": () => import("@/pages/admin/AdminInventoryReportsPage"),
  "/admin/suppliers": () => import("@/pages/admin/AdminSuppliersPage"),
  "/admin/procurement/requisitions": () => import("@/pages/admin/AdminPurchaseRequisitionsPage"),
  "/admin/procurement/orders": () => import("@/pages/admin/AdminPurchaseOrdersPage"),
  "/admin/procurement/reports": () => import("@/pages/admin/AdminProcurementReportsPage"),
  "/admin/recipes": () => import("@/pages/admin/AdminRecipesPage"),
  "/admin/ingredient-requirements": () => import("@/pages/admin/AdminIngredientRequirementsPage"),
  "/admin/production-ingredient-issues": () => import("@/pages/admin/AdminProductionIssuesPage"),
  "/admin/refunds": () => import("@/pages/admin/AdminRefundsPage"),
  "/admin/credit-notes": () => import("@/pages/admin/AdminCreditNotesPage"),
  "/admin/credit-reversals": () => import("@/pages/admin/AdminCreditReversalsPage"),
  "/admin/customers": () => import("@/pages/admin/AdminCustomersPage"),
  "/admin/crm": () => import("@/pages/admin/AdminCrmPage"),
  "/admin/customer-feedback": () => import("@/pages/admin/AdminFeedbackPage"),
  "/admin/loyalty": () => import("@/pages/admin/AdminLoyaltyPage"),
  "/admin/vouchers": () => import("@/pages/admin/AdminVouchersPage"),
  "/admin/marketing": () => import("@/pages/admin/AdminMarketingPage"),
  "/admin/chat": () => import("@/pages/admin/AdminChatPage"),
  "/admin/chat/settings": () => import("@/pages/admin/AdminChatSettingsPage"),
};

const started = new Set<string>();

/** Resolve a route (including a dynamic detail path) to its module loader. */
function loaderFor(path: string): Loader | undefined {
  const clean = path.split("?")[0].split("#")[0];
  if (ROUTE_MODULES[clean]) return ROUTE_MODULES[clean];

  // Detail routes reuse their section module, e.g. /admin/recipes/12.
  const segments = clean.split("/").filter(Boolean);
  while (segments.length > 1) {
    segments.pop();
    const candidate = `/${segments.join("/")}`;
    if (ROUTE_MODULES[candidate]) return ROUTE_MODULES[candidate];
  }

  return undefined;
}

/** Warm one route's module. Safe to call repeatedly; each module loads once. */
export function preloadRoute(path: string): void {
  const loader = loaderFor(path);
  if (!loader || started.has(path)) return;

  started.add(path);
  void loader().catch(() => {
    // A failed preload must never surface: the router loads it again on demand.
    started.delete(path);
  });
}

/** Warm several routes without blocking interaction. */
export function preloadRoutes(paths: string[], limit = 20): void {
  paths.slice(0, limit).forEach(preloadRoute);
}

/**
 * Warm the permitted routes once the browser is idle, so the first click on a
 * navigation item does not wait for its chunk.
 */
export function preloadOnIdle(paths: string[], limit = 20): () => void {
  const run = () => preloadRoutes(paths, limit);
  const idle = window.requestIdleCallback;

  if (typeof idle === "function") {
    const handle = idle(run, { timeout: 2000 });
    return () => window.cancelIdleCallback?.(handle);
  }

  const handle = window.setTimeout(run, 400);
  return () => window.clearTimeout(handle);
}
