import { Routes, Route, Navigate } from "react-router-dom";
import { lazy, Suspense } from "react";
import { useLocation } from "react-router-dom";
import { MotionConfig } from "framer-motion";
import ChatWidget from "@/components/public/ChatWidget";
import PublicLayout from "@/components/public/PublicLayout";
import AppBootGate from "@/components/ui/AppBootGate";
import { RouteTransitionFallback } from "@/components/ui/BrandedLoader";
const HomePage = lazy(() => import("@/pages/public/HomePage"));
const DeploymentSettingsPage = lazy(() => import("@/pages/public/DeploymentSettingsPage"));
const AboutPage = lazy(() => import("@/pages/public/AboutPage"));
const MenuPage = lazy(() => import("@/pages/public/MenuPage"));
const GalleryPage = lazy(() => import("@/pages/public/GalleryPage"));
const ContactPage = lazy(() => import("@/pages/public/ContactPage"));
const PaymentResultPage = lazy(() => import("@/pages/public/PaymentResultPage"));
const OrderTrackingPage = lazy(() => import("@/pages/public/OrderTrackingPage"));
const CateringRequestPage = lazy(() => import("@/pages/public/CateringRequestPage"));
const CateringTrackPage = lazy(() => import("@/pages/public/CateringTrackPage"));
const TrackCateringEnquiryPage = lazy(() => import("@/pages/public/TrackCateringEnquiryPage"));
const ReservationsPage = lazy(() => import("@/pages/public/ReservationsPage"));
const ReservationStatusPage = lazy(() => import("@/pages/public/ReservationStatusPage"));
const CustomerReservationsPage = lazy(() => import("@/pages/customer/CustomerReservationsPage"));
const CustomerReservationDetailPage = lazy(() => import("@/pages/customer/CustomerReservationDetailPage"));
const AdminReservationsPage = lazy(() => import("@/pages/admin/AdminReservationsPage"));
const AdminSeatingAreasPage = lazy(() => import("@/pages/admin/AdminSeatingAreasPage"));

// Admin Imports (Phase 4 Menu Management & Phase 5 Tables/QR)
import AdminLayout from "@/components/admin/AdminLayout";
import { ProtectedRoute } from "@/components/admin/ProtectedRoute";
const AdminLoginPage = lazy(() => import("@/pages/admin/AdminLoginPage"));
const AdminTwoFactorPage = lazy(() => import("@/pages/admin/AdminTwoFactorPage"));
const AdminMenuOverviewPage = lazy(() => import("@/pages/admin/AdminMenuOverviewPage"));
const AdminCategoriesPage = lazy(() => import("@/pages/admin/AdminCategoriesPage"));
const AdminMenuItemsPage = lazy(() => import("@/pages/admin/AdminMenuItemsPage"));
const AdminTablesPage = lazy(() => import("@/pages/admin/AdminTablesPage"));
const AdminQrCodesPage = lazy(() => import("@/pages/admin/AdminQrCodesPage"));
const WaiterDashboard = lazy(() => import("@/pages/admin/WaiterDashboard"));
const KitchenDashboard = lazy(() => import("@/pages/admin/KitchenDashboard"));
const AdminKitchenDisplayPage = lazy(() => import("@/pages/admin/AdminKitchenDisplayPage"));
const AdminReverbPage = lazy(() => import("@/pages/admin/AdminReverbPage"));
const QrLandingPage = lazy(() => import("@/pages/public/QrLandingPage"));

// Phase 8: Home Delivery
const DeliveryPage = lazy(() => import("@/pages/public/DeliveryPage"));
const DeliveryCheckoutPage = lazy(() => import("@/pages/public/DeliveryCheckoutPage"));
const DeliveryConfirmationPage = lazy(() => import("@/pages/public/DeliveryConfirmationPage"));
const DeliveryDashboard = lazy(() => import("@/pages/admin/DeliveryDashboard"));
const AdminDeliveryZonesPage = lazy(() => import("@/pages/admin/AdminDeliveryZonesPage"));

// Phase 9: Administration
const AdminDashboardPage = lazy(() => import("@/pages/admin/AdminDashboardPage"));
const AdminStaffPage = lazy(() => import("@/pages/admin/AdminStaffPage"));
const AdminRolesPage = lazy(() => import("@/pages/admin/AdminRolesPage"));
const AdminOrdersPage = lazy(() => import("@/pages/admin/AdminOrdersPage"));
const AdminSettingsPage = lazy(() => import("@/pages/admin/AdminSettingsPage"));
const AdminContentPage = lazy(() => import("@/pages/admin/AdminContentPage"));
const AdminAuditLogsPage = lazy(() => import("@/pages/admin/AdminAuditLogsPage"));
const AdminNotificationsPage = lazy(() => import("@/pages/admin/AdminNotificationsPage"));
const AdminOrganisationDetailPage = lazy(() => import("@/pages/admin/AdminOrganisationDetailPage"));
const AdminNotificationDetailPage = lazy(() => import("@/pages/admin/AdminNotificationDetailPage"));
const AdminProfilePage = lazy(() => import("@/pages/admin/AdminProfilePage"));
const AdminFinancialsPage = lazy(() => import("@/pages/admin/AdminFinancialsPage"));
const AdminFinancialManagementPage = lazy(() => import("@/pages/admin/AdminFinancialManagementPage"));
const AdminFinancialCategoriesPage = lazy(() => import("@/pages/admin/AdminFinancialCategoriesPage"));
const AdminReceivablesPage = lazy(() => import("@/pages/admin/AdminReceivablesPage"));
const AdminPayablesPage = lazy(() => import("@/pages/admin/AdminPayablesPage"));
const AdminCreditLimitsPage = lazy(() => import("@/pages/admin/AdminCreditLimitsPage"));
const AdminCostCentresPage = lazy(() => import("@/pages/admin/AdminCostCentresPage"));
const AdminOperationalSummaryPage = lazy(() => import("@/pages/admin/AdminOperationalSummaryPage"));
const AdminContractsPage = lazy(() => import("@/pages/admin/AdminContractsPage"));
const AdminRecurringMealsPage = lazy(() => import("@/pages/admin/AdminRecurringMealsPage"));
const AdminPaymentAllocationsPage = lazy(() => import("@/pages/admin/AdminPaymentAllocationsPage"));
const AdminCustomersPage = lazy(() => import("@/pages/admin/AdminCustomersPage"));
const AdminChatPage = lazy(() => import("@/pages/admin/AdminChatPage"));
const AdminChatSettingsPage = lazy(() => import("@/pages/admin/AdminChatSettingsPage"));
const CustomerLoginPage = lazy(() => import("@/pages/customer/CustomerLoginPage"));
const CustomerRegisterPage = lazy(() => import("@/pages/customer/CustomerRegisterPage"));
const CustomerAccountPage = lazy(() => import("@/pages/customer/CustomerAccountPage"));
const CustomerDepositsPage = lazy(() => import("@/pages/customer/CustomerDepositsPage"));
const CustomerAddressesPage = lazy(() => import("@/pages/customer/CustomerAddressesPage"));
const CustomerProtectedRoute = lazy(() => import("@/pages/customer/CustomerProtectedRoute"));
const OrganisationsPage = lazy(() => import("@/pages/customer/OrganisationsPage"));
const OrganisationDetailPage = lazy(() => import("@/pages/customer/OrganisationDetailPage"));
const CustomerDocumentsPage = lazy(() => import("@/pages/customer/CustomerDocumentsPage"));
const NotificationCentrePage = lazy(() => import("@/pages/customer/NotificationCentrePage"));
const CustomerNotificationDetailPage = lazy(() => import("@/pages/customer/CustomerNotificationDetailPage"));
const CustomerPaymentsPage = lazy(() => import("@/pages/customer/CustomerPaymentsPage"));
const CustomerDocumentDetailPage = lazy(() => import("@/pages/customer/CustomerDocumentDetailPage"));
const CustomerCateringPage = lazy(() => import("@/pages/customer/CustomerCateringPage"));
const CustomerCateringDetailPage = lazy(() => import("@/pages/customer/CustomerCateringDetailPage"));
const CorporateDashboardPage = lazy(() => import("@/pages/customer/CorporateDashboardPage"));
const CorporateWeeklyMenuPage = lazy(() => import("@/pages/customer/CorporateWeeklyMenuPage"));
const CorporateOrdersPage = lazy(() => import("@/pages/customer/CorporateOrdersPage"));
const CorporateNewOrderPage = lazy(() => import("@/pages/customer/CorporateNewOrderPage"));
const CorporateOrderDetailPage = lazy(() => import("@/pages/customer/CorporateOrderDetailPage"));
const OrganisationContractsPage = lazy(() => import("@/pages/customer/OrganisationContractsPage"));
const SchoolDashboardPage = lazy(() => import("@/pages/customer/SchoolDashboardPage"));
const SchoolAccountPage = lazy(() => import("@/pages/customer/SchoolAccountPage"));
const SchoolStudentsPage = lazy(() => import("@/pages/customer/SchoolStudentsPage"));
const SchoolWeeklyMenuPage = lazy(() => import("@/pages/customer/SchoolWeeklyMenuPage"));
const SchoolNewOrderPage = lazy(() => import("@/pages/customer/SchoolNewOrderPage"));
const SchoolOrdersPage = lazy(() => import("@/pages/customer/SchoolOrdersPage"));
const SchoolOrderDetailPage = lazy(() => import("@/pages/customer/SchoolOrderDetailPage"));
const AdminWeeklyMenusPage = lazy(() => import("@/pages/admin/AdminWeeklyMenusPage"));
const AdminCorporateOrdersPage = lazy(() => import("@/pages/admin/AdminCorporateOrdersPage"));
const AdminSchoolsPage = lazy(() => import("@/pages/admin/AdminSchoolsPage"));
const AdminSchoolOrdersPage = lazy(() => import("@/pages/admin/AdminSchoolOrdersPage"));
const AdminSchoolProductionPage = lazy(() => import("@/pages/admin/AdminSchoolProductionPage"));
const AdminCateringPage = lazy(() => import("@/pages/admin/AdminCateringPage"));
const AdminCateringProductionPage = lazy(() => import("@/pages/admin/AdminCateringProductionPage"));
const AdminProductionPage = lazy(() => import("@/pages/admin/AdminProductionPage"));
const AdminPackagingPage = lazy(() => import("@/pages/admin/AdminPackagingPage"));
const AdminDispatchPage = lazy(() => import("@/pages/admin/AdminDispatchPage"));
const AdminFleetPage = lazy(() => import("@/pages/admin/AdminFleetPage"));
const AdminDispatchCentrePage = lazy(() => import("@/pages/admin/AdminDispatchCentrePage"));
const AdminDeliveryOperationsPage = lazy(() => import("@/pages/admin/AdminDeliveryOperationsPage"));
const DriverWorkspacePage = lazy(() => import("@/pages/admin/DriverWorkspacePage"));
const AdminCommercialDocumentsPage = lazy(() => import("@/pages/admin/AdminCommercialDocumentsPage"));
const AdminCustomerCreditPage = lazy(() => import("@/pages/admin/AdminCustomerCreditPage"));
const AdminRefundsPage = lazy(() => import("@/pages/admin/AdminRefundsPage"));
const AdminCreditNotesPage = lazy(() => import("@/pages/admin/AdminCreditNotesPage"));
const AdminCreditReversalsPage = lazy(() => import("@/pages/admin/AdminCreditReversalsPage"));
const AdminReportsPage = lazy(() => import("@/pages/admin/AdminReportsPage"));

// Phase 20: CRM, internal feedback, loyalty, vouchers and marketing.
const AdminCrmPage = lazy(() => import("@/pages/admin/AdminCrmPage"));
const AdminFeedbackPage = lazy(() => import("@/pages/admin/AdminFeedbackPage"));
const AdminLoyaltyPage = lazy(() => import("@/pages/admin/AdminLoyaltyPage"));
const AdminVouchersPage = lazy(() => import("@/pages/admin/AdminVouchersPage"));
const AdminMarketingPage = lazy(() => import("@/pages/admin/AdminMarketingPage"));
const CustomerLoyaltyPage = lazy(() => import("@/pages/customer/CustomerLoyaltyPage"));
const CustomerFeedbackPage = lazy(() => import("@/pages/customer/CustomerFeedbackPage"));
const CustomerMarketingPage = lazy(() => import("@/pages/customer/CustomerMarketingPage"));
const PasswordRecoveryPage = lazy(() => import("@/pages/account/PasswordRecoveryPage"));
const NotFoundPage = lazy(() => import("@/pages/public/NotFoundPage"));

// Login devices, session management and security monitoring.
const CustomerSecurityPage = lazy(() => import("@/pages/customer/CustomerSecurityPage"));
const AdminProfileSecurityPage = lazy(() => import("@/pages/admin/AdminProfileSecurityPage"));
const AdminSecurityPage = lazy(() => import("@/pages/admin/AdminSecurityPage"));
const LoginConfirmationPage = lazy(() => import("@/pages/public/LoginConfirmationPage"));

// Phase 21: inventory, procurement and supplier management.
const AdminInventoryPage = lazy(() => import("@/pages/admin/AdminInventoryPage"));
const AdminStockItemsPage = lazy(() => import("@/pages/admin/AdminStockItemsPage"));
const AdminStockOperationsPage = lazy(() => import("@/pages/admin/AdminStockOperationsPage"));
const AdminStockCountsPage = lazy(() => import("@/pages/admin/AdminStockCountsPage"));
const AdminInventoryReportsPage = lazy(() => import("@/pages/admin/AdminInventoryReportsPage"));
const AdminSuppliersPage = lazy(() => import("@/pages/admin/AdminSuppliersPage"));
const AdminPurchaseRequisitionsPage = lazy(() => import("@/pages/admin/AdminPurchaseRequisitionsPage"));
const AdminPurchaseOrdersPage = lazy(() => import("@/pages/admin/AdminPurchaseOrdersPage"));
const AdminProcurementReportsPage = lazy(() => import("@/pages/admin/AdminProcurementReportsPage"));

// Phase 22: recipes, ingredient requirements and production ingredient issues.
const AdminRecipesPage = lazy(() => import("@/pages/admin/AdminRecipesPage"));
const AdminRecipeDetailPage = lazy(() => import("@/pages/admin/AdminRecipeDetailPage"));
const AdminIngredientRequirementsPage = lazy(() => import("@/pages/admin/AdminIngredientRequirementsPage"));
const AdminProductionIssuesPage = lazy(() => import("@/pages/admin/AdminProductionIssuesPage"));

// Phase 27: AI-assisted forecasting and business intelligence.
const AdminIntelligenceDashboardPage = lazy(() => import("@/pages/admin/AdminIntelligenceDashboardPage"));
const AdminIngredientForecastPage = lazy(() => import("@/pages/admin/AdminIngredientForecastPage"));
const AdminProductionForecastPage = lazy(() => import("@/pages/admin/AdminProductionForecastPage"));
const AdminPurchasingSuggestionsPage = lazy(() => import("@/pages/admin/AdminPurchasingSuggestionsPage"));
const AdminMenuPlanningPage = lazy(() => import("@/pages/admin/AdminMenuPlanningPage"));
const AdminSalesInsightPage = lazy(() => import("@/pages/admin/AdminSalesInsightPage"));
const AdminReservationTrendsPage = lazy(() => import("@/pages/admin/AdminReservationTrendsPage"));
const AdminAnomaliesPage = lazy(() => import("@/pages/admin/AdminAnomaliesPage"));
const AdminIntelligenceAssistantPage = lazy(() => import("@/pages/admin/AdminIntelligenceAssistantPage"));
const AdminCulinaryIntelligencePage = lazy(() => import("@/pages/admin/AdminCulinaryIntelligencePage"));

function App() {
  const location = useLocation();
  return (
    <MotionConfig reducedMotion="user">
    <AppBootGate>
    <Suspense fallback={<RouteTransitionFallback />}>
    <Routes>
      {/* Deployment Settings is part of the public website. The old admin URL
          forwards to it so existing bookmarks keep working. */}
      <Route path="/admin/deployment" element={<Navigate to="/deployment-settings" replace />} />
      {/* Public Restaurant Website */}
      <Route path="/" element={<PublicLayout />}>
        <Route index element={<HomePage />} />
        <Route path="deployment-settings" element={<DeploymentSettingsPage />} />
        <Route path="about" element={<AboutPage />} />
        <Route path="menu" element={<MenuPage />} />
        <Route path="gallery" element={<GalleryPage />} />
        <Route path="contact" element={<ContactPage />} />
        <Route path="catering" element={<CateringRequestPage />} />
        <Route path="catering/track" element={<CateringTrackPage />} />
        {/* Public target of the "Track Catering Enquiry" e-mail link. */}
        <Route path="track-catering-enquiry" element={<TrackCateringEnquiryPage />} />
        <Route path="reservations" element={<ReservationsPage />} />
        <Route path="reservations/:reference" element={<ReservationStatusPage />} />
        <Route path="account" element={<CustomerProtectedRoute><CustomerAccountPage /></CustomerProtectedRoute>} />
        <Route path="account/organisations" element={<CustomerProtectedRoute><OrganisationsPage /></CustomerProtectedRoute>} />
        <Route path="account/organisations/:organisationId" element={<CustomerProtectedRoute><OrganisationDetailPage /></CustomerProtectedRoute>} />
        <Route path="account/addresses" element={<CustomerProtectedRoute><CustomerAddressesPage /></CustomerProtectedRoute>} />
        {/* The customer's own login devices, sessions, history and alerts. */}
        <Route path="account/security" element={<CustomerProtectedRoute><CustomerSecurityPage /></CustomerProtectedRoute>} />
        <Route path="account/deposits" element={<CustomerProtectedRoute><CustomerDepositsPage /></CustomerProtectedRoute>} />
        <Route path="account/notifications" element={<CustomerProtectedRoute><NotificationCentrePage /></CustomerProtectedRoute>} />
        <Route path="account/notifications/:notificationId" element={<CustomerProtectedRoute><CustomerNotificationDetailPage /></CustomerProtectedRoute>} />
        {/* Phase 20: the customer's own loyalty, internal feedback and marketing consent. */}
        <Route path="account/loyalty" element={<CustomerProtectedRoute><CustomerLoyaltyPage /></CustomerProtectedRoute>} />
        <Route path="account/feedback" element={<CustomerProtectedRoute><CustomerFeedbackPage /></CustomerProtectedRoute>} />
        <Route path="account/marketing" element={<CustomerProtectedRoute><CustomerMarketingPage /></CustomerProtectedRoute>} />
        <Route path="account/documents" element={<CustomerProtectedRoute><CustomerDocumentsPage /></CustomerProtectedRoute>} />
        <Route path="account/payments" element={<CustomerProtectedRoute><CustomerPaymentsPage /></CustomerProtectedRoute>} />
        <Route path="account/documents/:documentType/:documentId" element={<CustomerProtectedRoute><CustomerDocumentDetailPage /></CustomerProtectedRoute>} />
        <Route path="account/reservations" element={<CustomerProtectedRoute><CustomerReservationsPage /></CustomerProtectedRoute>} />
        <Route path="account/reservations/:reference" element={<CustomerProtectedRoute><CustomerReservationDetailPage /></CustomerProtectedRoute>} />
        <Route path="account/catering" element={<CustomerProtectedRoute><CustomerCateringPage /></CustomerProtectedRoute>} />
        <Route path="account/catering/:reference" element={<CustomerProtectedRoute><CustomerCateringDetailPage /></CustomerProtectedRoute>} />
        <Route path="account/corporate" element={<CustomerProtectedRoute><CorporateDashboardPage /></CustomerProtectedRoute>} />
        <Route path="account/corporate/:organisationId/menu" element={<CustomerProtectedRoute><CorporateWeeklyMenuPage /></CustomerProtectedRoute>} />
        <Route path="account/corporate/:organisationId/orders" element={<CustomerProtectedRoute><CorporateOrdersPage /></CustomerProtectedRoute>} />
        <Route path="account/corporate/:organisationId/orders/new" element={<CustomerProtectedRoute><CorporateNewOrderPage /></CustomerProtectedRoute>} />
        <Route path="account/corporate/:organisationId/orders/:reference" element={<CustomerProtectedRoute><CorporateOrderDetailPage /></CustomerProtectedRoute>} />
        <Route path="account/organisations/:organisationId/contracts" element={<CustomerProtectedRoute><OrganisationContractsPage /></CustomerProtectedRoute>} />
        <Route path="account/schools" element={<CustomerProtectedRoute><SchoolDashboardPage /></CustomerProtectedRoute>} />
        <Route path="account/schools/:organisationId" element={<CustomerProtectedRoute><SchoolAccountPage /></CustomerProtectedRoute>} />
        <Route path="account/schools/:organisationId/students" element={<CustomerProtectedRoute><SchoolStudentsPage /></CustomerProtectedRoute>} />
        <Route path="account/schools/:organisationId/menus" element={<CustomerProtectedRoute><SchoolWeeklyMenuPage /></CustomerProtectedRoute>} />
        <Route path="account/schools/:organisationId/orders" element={<CustomerProtectedRoute><SchoolOrdersPage /></CustomerProtectedRoute>} />
        <Route path="account/schools/:organisationId/orders/new" element={<CustomerProtectedRoute><SchoolNewOrderPage /></CustomerProtectedRoute>} />
        <Route path="account/schools/:organisationId/orders/:reference" element={<CustomerProtectedRoute><SchoolOrderDetailPage /></CustomerProtectedRoute>} />
      </Route>

      {/* Phase 8: Public Delivery Ordering (outside PublicLayout for full-screen UX) */}
      <Route path="/delivery" element={<DeliveryPage />} />
      <Route path="/delivery/checkout" element={<DeliveryCheckoutPage />} />
      <Route path="/delivery/confirmation/:orderNumber" element={<DeliveryConfirmationPage />} />
      <Route path="/payment/result" element={<PaymentResultPage />} />
      <Route path="/track-order" element={<OrderTrackingPage />} />

      {/* Customer Authentication (standalone AuthShell layout) */}
      <Route path="/account/login" element={<CustomerLoginPage />} />
      <Route path="/account/register" element={<CustomerRegisterPage />} />
      <Route path="/account/password/forgot" element={<PasswordRecoveryPage key="customer-request" accountType="customer" step="request" />} />
      <Route path="/account/password/verify" element={<PasswordRecoveryPage key="customer-verify" accountType="customer" step="verify" />} />
      <Route path="/account/password/reset" element={<PasswordRecoveryPage key="customer-reset" accountType="customer" step="reset" />} />

      {/* Public target of the single-use "was this you?" security e-mail link. */}
      <Route path="/security/login-confirmation/:publicId" element={<LoginConfirmationPage />} />

      {/* Admin Authentication */}
      <Route path="/admin/login" element={<AdminLoginPage />} />
      <Route path="/admin/2fa" element={<AdminTwoFactorPage />} />
      <Route path="/admin/password/forgot" element={<PasswordRecoveryPage key="staff-request" accountType="staff" step="request" />} />
      <Route path="/admin/password/verify" element={<PasswordRecoveryPage key="staff-verify" accountType="staff" step="verify" />} />
      <Route path="/admin/password/reset" element={<PasswordRecoveryPage key="staff-reset" accountType="staff" step="reset" />} />

      {/* Admin Management Shell */}
      <Route
        path="/admin"
        element={
          <ProtectedRoute>
            <AdminLayout />
          </ProtectedRoute>
        }
      >
        {/* Phase 9 Central Dashboard as /admin index */}
        <Route index element={<AdminDashboardPage />} />

        {/* Phase 4 & 5 Menu and Tables Management */}
        <Route path="menu-overview" element={<AdminMenuOverviewPage />} />
        <Route path="categories" element={<AdminCategoriesPage />} />
        <Route path="items" element={<AdminMenuItemsPage />} />
        <Route path="tables" element={<AdminTablesPage />} />
        <Route path="seating-areas" element={<ProtectedRoute requiredPermissions={["reservations.view", "reservations.manage", "reservations.resources.manage"]}><AdminSeatingAreasPage /></ProtectedRoute>} />
        <Route path="reservations" element={<ProtectedRoute requiredPermissions={["reservations.view", "reservations.manage", "reservations.approve"]}><AdminReservationsPage /></ProtectedRoute>} />
        <Route path="qr-codes" element={<AdminQrCodesPage />} />

        {/* Phase 7 & 8 Operations */}
        <Route path="waiter" element={<WaiterDashboard />} />
        <Route path="kitchen" element={<KitchenDashboard />} />
        <Route
          path="kitchen-display"
          element={
            <ProtectedRoute requiredPermissions={["kitchen.view"]}>
              <AdminKitchenDisplayPage />
            </ProtectedRoute>
          }
        />
        <Route path="reverb" element={<AdminReverbPage />} />
        <Route path="delivery" element={<DeliveryDashboard />} />
        <Route path="delivery-zones" element={<AdminDeliveryZonesPage />} />

        {/* Phase 9 Administration Deliverables */}
        <Route
          path="staff"
          element={
            <ProtectedRoute requiredPermissions={["staff.view", "staff.manage"]}>
              <AdminStaffPage />
            </ProtectedRoute>
          }
        />
        <Route
          path="roles"
          element={
            <ProtectedRoute requiredPermissions={["roles.manage"]}>
              <AdminRolesPage />
            </ProtectedRoute>
          }
        />
        <Route path="orders" element={<AdminOrdersPage />} />
        <Route path="settings" element={<AdminSettingsPage />} />
        <Route path="content" element={<AdminContentPage />} />
        <Route path="audit-logs" element={<AdminAuditLogsPage />} />
        <Route path="notifications" element={<AdminNotificationsPage />} />
        <Route path="notifications/:notificationId" element={<AdminNotificationDetailPage />} />
        {/* Read-only destination for an organisation notification. Reuses the
            existing corporate-order permission rather than adding a module. */}
        <Route
          path="organisations/:organisationId"
          element={
            <ProtectedRoute requiredPermissions={["corporate_orders.view", "corporate_orders.manage"]}>
              <AdminOrganisationDetailPage />
            </ProtectedRoute>
          }
        />
        {/* Phase 19: management reporting. The page itself shows only the report tabs the user may open. */}
        <Route
          path="reports"
          element={
            <ProtectedRoute
              requiredPermissions={[
                "reports.dashboard.view", "reports.catering.view", "reports.corporate.view", "reports.school.view",
                "reports.production.view", "reports.delivery.view", "reports.reservations.view", "reports.quotations.view",
                "reports.receivables.view", "reports.payments.view", "reports.refunds.view", "reports.customers.view",
                "reports.exceptions.view",
              ]}
            >
              <AdminReportsPage />
            </ProtectedRoute>
          }
        />
        <Route path="profile" element={<AdminProfilePage />} />
        {/* The signed-in staff member's own devices and sessions. */}
        <Route path="profile/security" element={<AdminProfileSecurityPage />} />
        {/* Central security monitoring. The page shows only the tabs the viewer's
            permissions allow, and every API endpoint re-checks its own permission. */}
        <Route
          path="security"
          element={
            <ProtectedRoute
              requiredPermissions={[
                "security.login_activity.view",
                "security.alerts.view",
                "security.active_sessions.view",
                "security.devices.view",
              ]}
            >
              <AdminSecurityPage />
            </ProtectedRoute>
          }
        />
        <Route path="financials" element={<AdminFinancialsPage />} />
        {/* Phase 25: financial management records, receivables, payables and controls. */}
        <Route path="financials/management" element={<ProtectedRoute requiredPermissions={["financials.categories.view", "financials.receivables.view", "financials.payables.view", "financials.credit_limits.view", "financials.credit_limits.set", "financials.cost_centres.view", "financials.operational_summary.view"]}><AdminFinancialManagementPage /></ProtectedRoute>} />
        <Route path="financials/categories" element={<ProtectedRoute requiredPermissions={["financials.categories.view"]}><AdminFinancialCategoriesPage /></ProtectedRoute>} />
        <Route path="financials/receivables" element={<ProtectedRoute requiredPermissions={["financials.receivables.view"]}><AdminReceivablesPage /></ProtectedRoute>} />
        <Route path="financials/payables" element={<ProtectedRoute requiredPermissions={["financials.payables.view"]}><AdminPayablesPage /></ProtectedRoute>} />
        <Route path="financials/credit-limits" element={<ProtectedRoute requiredPermissions={["financials.credit_limits.view", "financials.credit_limits.set"]}><AdminCreditLimitsPage /></ProtectedRoute>} />
        <Route path="financials/cost-centres" element={<ProtectedRoute requiredPermissions={["financials.cost_centres.view"]}><AdminCostCentresPage /></ProtectedRoute>} />
        <Route path="financials/operational-summary" element={<ProtectedRoute requiredPermissions={["financials.operational_summary.view"]}><AdminOperationalSummaryPage /></ProtectedRoute>} />
        {/* Phase 26: service contracts and recurring meal services. */}
        <Route path="contracts" element={<ProtectedRoute requiredPermissions={["contracts.view"]}><AdminContractsPage /></ProtectedRoute>} />
        <Route path="recurring-meals" element={<ProtectedRoute requiredPermissions={["recurring_meals.view"]}><AdminRecurringMealsPage /></ProtectedRoute>} />
        <Route path="payment-allocations" element={<ProtectedRoute requiredPermissions={["financials.allocations.view", "financials.allocations.manage"]}><AdminPaymentAllocationsPage /></ProtectedRoute>} />
        {/* Phase 27: forecasting and business intelligence. Each route carries
            the same permission its API endpoint requires. */}
        <Route path="intelligence" element={<ProtectedRoute requiredPermissions={["business_intelligence.dashboard.view"]}><AdminIntelligenceDashboardPage /></ProtectedRoute>} />
        <Route path="intelligence/ingredient-forecast" element={<ProtectedRoute requiredPermissions={["forecasting.ingredients.view"]}><AdminIngredientForecastPage /></ProtectedRoute>} />
        <Route path="intelligence/production-forecast" element={<ProtectedRoute requiredPermissions={["forecasting.production.view"]}><AdminProductionForecastPage /></ProtectedRoute>} />
        <Route path="intelligence/purchasing-suggestions" element={<ProtectedRoute requiredPermissions={["forecasting.purchasing.view"]}><AdminPurchasingSuggestionsPage /></ProtectedRoute>} />
        <Route path="intelligence/menu-planning" element={<ProtectedRoute requiredPermissions={["forecasting.menu.view"]}><AdminMenuPlanningPage /></ProtectedRoute>} />
        <Route path="intelligence/sales" element={<ProtectedRoute requiredPermissions={["business_intelligence.sales.view"]}><AdminSalesInsightPage /></ProtectedRoute>} />
        <Route path="intelligence/reservations" element={<ProtectedRoute requiredPermissions={["business_intelligence.reservations.view", "business_intelligence.events.view"]}><AdminReservationTrendsPage /></ProtectedRoute>} />
        <Route path="intelligence/anomalies" element={<ProtectedRoute requiredPermissions={["business_intelligence.anomalies.view"]}><AdminAnomaliesPage /></ProtectedRoute>} />
        <Route path="intelligence/culinary" element={<ProtectedRoute requiredPermissions={["business_intelligence.ai_assistant.use"]}><AdminCulinaryIntelligencePage /></ProtectedRoute>} />
        <Route path="intelligence/assistant" element={<ProtectedRoute requiredPermissions={["business_intelligence.ai_assistant.use"]}><AdminIntelligenceAssistantPage /></ProtectedRoute>} />
        <Route path="customer-credit" element={<ProtectedRoute requiredPermissions={["financials.deposits.view", "financials.deposits.manage", "financials.customer_credit.view", "financials.customer_credit.manage"]}><AdminCustomerCreditPage /></ProtectedRoute>} />
        <Route path="commercial-documents" element={<ProtectedRoute requiredPermissions={["commercial_documents.view"]}><AdminCommercialDocumentsPage /></ProtectedRoute>} />
        <Route path="catering" element={<ProtectedRoute requiredPermissions={["catering.requests.view", "catering.orders.view", "catering.production.view", "catering.quotations.manage"]}><AdminCateringPage /></ProtectedRoute>} />
        <Route path="catering/production" element={<ProtectedRoute requiredPermissions={["catering.production.view", "catering.fulfilment.manage", "catering.orders.view"]}><AdminCateringProductionPage /></ProtectedRoute>} />
        <Route path="weekly-menus" element={<ProtectedRoute requiredPermissions={["weekly_menus.view", "weekly_menus.manage"]}><AdminWeeklyMenusPage /></ProtectedRoute>} />
        <Route path="corporate-orders" element={<ProtectedRoute requiredPermissions={["corporate_orders.view", "corporate_orders.manage", "corporate_orders.approve"]}><AdminCorporateOrdersPage /></ProtectedRoute>} />
        <Route path="schools" element={<ProtectedRoute requiredPermissions={["school_accounts.view", "school_accounts.manage"]}><AdminSchoolsPage /></ProtectedRoute>} />
        <Route path="school-orders" element={<ProtectedRoute requiredPermissions={["school_orders.view", "school_orders.manage", "school_orders.approve"]}><AdminSchoolOrdersPage /></ProtectedRoute>} />
        <Route path="school-orders/production" element={<ProtectedRoute requiredPermissions={["school_orders.production.view"]}><AdminSchoolProductionPage /></ProtectedRoute>} />
        {/* Phase 17: unified production, packaging and dispatch workspaces. */}
        <Route path="production" element={<ProtectedRoute requiredPermissions={["production.view"]}><AdminProductionPage /></ProtectedRoute>} />
        <Route path="production/packaging" element={<ProtectedRoute requiredPermissions={["production.packaging.view"]}><AdminPackagingPage /></ProtectedRoute>} />
        <Route path="production/dispatch" element={<ProtectedRoute requiredPermissions={["delivery.dispatch.view"]}><AdminDispatchPage /></ProtectedRoute>} />
        {/* Phase 24: delivery fleet, dispatch command centre and driver workspace. */}
        <Route path="delivery/fleet" element={<ProtectedRoute requiredPermissions={["fleet.view"]}><AdminFleetPage /></ProtectedRoute>} />
        <Route path="delivery/dispatch" element={<ProtectedRoute requiredPermissions={["delivery.dispatch.view", "deliveries.view"]}><AdminDispatchCentrePage /></ProtectedRoute>} />
        <Route path="delivery/operations" element={<ProtectedRoute requiredPermissions={["reports.delivery.view", "deliveries.view"]}><AdminDeliveryOperationsPage /></ProtectedRoute>} />
        <Route path="my-deliveries" element={<ProtectedRoute requiredPermissions={["driver.deliveries.view_own"]}><DriverWorkspacePage /></ProtectedRoute>} />
        {/* Phase 21: inventory, procurement and suppliers. Each page gates its own actions. */}
        <Route path="inventory" element={<ProtectedRoute requiredPermissions={["inventory.view"]}><AdminInventoryPage /></ProtectedRoute>} />
        <Route path="inventory/items" element={<ProtectedRoute requiredPermissions={["inventory.view"]}><AdminStockItemsPage /></ProtectedRoute>} />
        <Route path="inventory/operations" element={<ProtectedRoute requiredPermissions={["inventory.view"]}><AdminStockOperationsPage /></ProtectedRoute>} />
        <Route path="inventory/counts" element={<ProtectedRoute requiredPermissions={["inventory.view"]}><AdminStockCountsPage /></ProtectedRoute>} />
        <Route path="inventory/reports" element={<ProtectedRoute requiredPermissions={["inventory.view_reports", "inventory.view"]}><AdminInventoryReportsPage /></ProtectedRoute>} />
        <Route path="suppliers" element={<ProtectedRoute requiredPermissions={["suppliers.view"]}><AdminSuppliersPage /></ProtectedRoute>} />
        <Route path="procurement/requisitions" element={<ProtectedRoute requiredPermissions={["procurement.view"]}><AdminPurchaseRequisitionsPage /></ProtectedRoute>} />
        <Route path="procurement/orders" element={<ProtectedRoute requiredPermissions={["procurement.view"]}><AdminPurchaseOrdersPage /></ProtectedRoute>} />
        <Route path="procurement/reports" element={<ProtectedRoute requiredPermissions={["procurement.view_reports", "procurement.view"]}><AdminProcurementReportsPage /></ProtectedRoute>} />
        {/* Phase 22: recipes, ingredient requirements and production ingredient issues. */}
        <Route path="recipes" element={<ProtectedRoute requiredPermissions={["recipes.view"]}><AdminRecipesPage /></ProtectedRoute>} />
        <Route path="recipes/:id" element={<ProtectedRoute requiredPermissions={["recipes.view"]}><AdminRecipeDetailPage /></ProtectedRoute>} />
        <Route path="ingredient-requirements" element={<ProtectedRoute requiredPermissions={["ingredient_requirements.view"]}><AdminIngredientRequirementsPage /></ProtectedRoute>} />
        <Route path="production-ingredient-issues" element={<ProtectedRoute requiredPermissions={["production_ingredients.view"]}><AdminProductionIssuesPage /></ProtectedRoute>} />
        <Route path="refunds" element={<ProtectedRoute requiredPermissions={["financials.refunds.view", "financials.refunds.initiate", "financials.refunds.approve"]}><AdminRefundsPage /></ProtectedRoute>} />
        <Route path="credit-notes" element={<ProtectedRoute requiredPermissions={["financials.credit_notes.view", "financials.credit_notes.create", "financials.credit_notes.approve"]}><AdminCreditNotesPage /></ProtectedRoute>} />
        <Route path="credit-reversals" element={<ProtectedRoute requiredPermissions={["financials.credit_reversals.view", "financials.credit_reversals.initiate", "financials.credit_reversals.approve"]}><AdminCreditReversalsPage /></ProtectedRoute>} />
        <Route path="customers" element={<ProtectedRoute requiredPermissions={["customers.view"]}><AdminCustomersPage /></ProtectedRoute>} />
        {/* Phase 20: CRM, internal feedback, loyalty, vouchers and marketing.
            Each route carries the same permission its navigation entry uses. */}
        <Route path="crm" element={<ProtectedRoute requiredPermissions={["crm.view"]}><AdminCrmPage /></ProtectedRoute>} />
        <Route path="customer-feedback" element={<ProtectedRoute requiredPermissions={["crm.view_feedback"]}><AdminFeedbackPage /></ProtectedRoute>} />
        <Route path="loyalty" element={<ProtectedRoute requiredPermissions={["loyalty.view"]}><AdminLoyaltyPage /></ProtectedRoute>} />
        <Route path="vouchers" element={<ProtectedRoute requiredPermissions={["marketing.view", "marketing.manage_vouchers"]}><AdminVouchersPage /></ProtectedRoute>} />
        <Route path="marketing" element={<ProtectedRoute requiredPermissions={["marketing.view"]}><AdminMarketingPage /></ProtectedRoute>} />
        <Route path="chat" element={<AdminChatPage />} />
        <Route path="chat/settings" element={<AdminChatSettingsPage />} />
      </Route>

      {/* Public Table QR Landing Route */}
      <Route path="/table/:token" element={<QrLandingPage />} />
      <Route path="/table" element={<QrLandingPage />} />

      {/* Unknown paths render the application's own not-found state instead of
          silently showing the homepage. */}
      <Route path="*" element={<NotFoundPage />} />
    </Routes>
    </Suspense>
    {!location.pathname.startsWith("/admin") && <ChatWidget />}
    </AppBootGate>
    </MotionConfig>
  );
}

export default App;
