<?php

use App\Http\Controllers\Api\V1\Admin\AdminAuditLogController;
use App\Http\Controllers\Api\V1\Admin\AdminNotificationController;
use App\Http\Controllers\Api\V1\Admin\ServiceOverviewController;
use App\Http\Controllers\Api\V1\Admin\AdminCommunicationSettingsController;
use App\Http\Controllers\Api\V1\Admin\Finance\CostCentreController;
use App\Http\Controllers\Api\V1\Admin\Finance\CustomerCreditLimitController;
use App\Http\Controllers\Api\V1\Admin\Finance\FinancialCategoryController;
use App\Http\Controllers\Api\V1\Admin\Finance\OperationalSummaryController;
use App\Http\Controllers\Api\V1\Admin\Finance\PayablesController;
use App\Http\Controllers\Api\V1\Admin\Finance\ReceivablesController;
use App\Http\Controllers\Api\V1\Admin\Contracts\RecurringOccurrenceController;
use App\Http\Controllers\Api\V1\Admin\Contracts\RecurringPlanController;
use App\Http\Controllers\Api\V1\Admin\Contracts\ServiceContractController;
use App\Http\Controllers\Api\V1\OrganisationContractController;
use App\Http\Controllers\Api\V1\Admin\AdminCustomerController;
use App\Http\Controllers\Api\V1\Admin\AdminLoyaltyController;
use App\Http\Controllers\Api\V1\Admin\AdminLoyaltyRewardController;
use App\Http\Controllers\Api\V1\Admin\CrmCustomerController;
use App\Http\Controllers\Api\V1\Admin\CustomerFeedbackController as AdminCustomerFeedbackController;
use App\Http\Controllers\Api\V1\Admin\MarketingController;
use App\Http\Controllers\Api\V1\Admin\VoucherController;
use App\Http\Controllers\Api\V1\CustomerFeedbackController;
use App\Http\Controllers\Api\V1\CustomerLoyaltyController;
use App\Http\Controllers\Api\V1\CustomerMarketingConsentController;
use App\Http\Controllers\Api\V1\Admin\AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\AdminOrderController;
use App\Http\Controllers\Api\V1\Admin\AdminRolePermissionController;
use App\Http\Controllers\Api\V1\Admin\AdminStaffController;
use App\Http\Controllers\Api\V1\Admin\AdminStaffSecurityController;
use App\Http\Controllers\Api\V1\Passkey\PasskeyLoginController;
use App\Http\Controllers\Api\V1\Passkey\PasskeySettingsController;
use App\Http\Controllers\Api\V1\Security\AlertController as SecurityAlertController;
use App\Http\Controllers\Api\V1\Security\ConfirmationController as SecurityConfirmationController;
use App\Http\Controllers\Api\V1\Security\DeviceController as SecurityDeviceController;
use App\Http\Controllers\Api\V1\Security\LoginEventController as SecurityLoginEventController;
use App\Http\Controllers\Api\V1\Security\SessionController as SecuritySessionController;
use App\Http\Controllers\Api\V1\Admin\Security\AlertController as AdminSecurityAlertController;
use App\Http\Controllers\Api\V1\Admin\Security\BlockedDeviceController as AdminSecurityBlockedDeviceController;
use App\Http\Controllers\Api\V1\Admin\Security\DeviceController as AdminSecurityDeviceController;
use App\Http\Controllers\Api\V1\Admin\Security\LoginActivityController as AdminSecurityLoginActivityController;
use App\Http\Controllers\Api\V1\Admin\Security\SessionController as AdminSecuritySessionController;
use App\Http\Controllers\Api\V1\TwoFactor\TwoFactorLoginController;
use App\Http\Controllers\Api\V1\TwoFactor\TwoFactorSettingsController;
use App\Http\Controllers\Api\V1\Admin\AdminTableQrController;
use App\Http\Controllers\Api\V1\Admin\AdminEmailPreviewController;
use App\Http\Controllers\Api\V1\Admin\AdminWebsiteContentController;
use App\Http\Controllers\Api\V1\Admin\DeliveryDispatchController;
use App\Http\Controllers\Api\V1\Admin\DeliveryFleetController;
use App\Http\Controllers\Api\V1\Admin\DeliveryZoneController;
use App\Http\Controllers\Api\V1\Driver\DriverWorkspaceController;
use App\Http\Controllers\Api\V1\Admin\MenuCategoryController;
use App\Http\Controllers\Api\V1\Admin\RestaurantTableController;
use App\Http\Controllers\Api\V1\Admin\MenuItemController;
use App\Http\Controllers\Api\V1\Admin\MenuOverviewController;
use App\Http\Controllers\Api\V1\Admin\MenuPriceController;
use App\Http\Controllers\Api\V1\Admin\KitchenController;
use App\Http\Controllers\Api\V1\Admin\ProductionController;
use App\Http\Controllers\Api\V1\Admin\ReportingController;
use App\Http\Controllers\Api\V1\Admin\Intelligence\AnomalyController as IntelligenceAnomalyController;
use App\Http\Controllers\Api\V1\Admin\Intelligence\ForecastController as IntelligenceForecastController;
use App\Http\Controllers\Api\V1\Admin\Intelligence\IntelligenceDashboardController;
use App\Http\Controllers\Api\V1\Admin\Intelligence\CulinaryIntelligenceController;
use App\Http\Controllers\Api\V1\Admin\Intelligence\ManagementAssistantController;
use App\Http\Controllers\Api\V1\Admin\Intelligence\MenuPlanningController;
use App\Http\Controllers\Api\V1\Admin\Intelligence\ReservationTrendController;
use App\Http\Controllers\Api\V1\Admin\Intelligence\SalesInsightController;
use App\Http\Controllers\Api\V1\Admin\RestaurantSettingController;
use App\Http\Controllers\Api\V1\Admin\ReverbController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AccountVerificationController;
use App\Http\Controllers\Api\V1\PasswordRecoveryController;
use App\Http\Controllers\Api\V1\ContactController;
use App\Http\Controllers\Api\V1\CustomerAddressController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerCreditController;
use App\Http\Controllers\Api\V1\CustomerDepositController;
use App\Http\Controllers\Api\V1\CustomerPaymentController;
use App\Http\Controllers\Api\V1\CustomerCommercialDocumentController;
use App\Http\Controllers\Api\V1\CustomerInvoicePaymentController;
use App\Http\Controllers\Api\V1\CustomerNotificationController;
use App\Http\Controllers\Api\V1\OrganisationController;
use App\Http\Controllers\Api\V1\OrganisationInvitationController;
use App\Http\Controllers\Api\V1\CateringController;
use App\Http\Controllers\Api\V1\ChatController;
use App\Http\Controllers\Api\V1\ReservationController;
use App\Http\Controllers\Api\V1\CustomerReservationController;
use App\Http\Controllers\Api\V1\CustomerReservationInvoiceController;
use App\Http\Controllers\Api\V1\CustomerPortalController;
use App\Http\Controllers\Api\V1\Admin\ReservationController as AdminReservationController;
use App\Http\Controllers\Api\V1\Admin\ReservationInvoiceController as AdminReservationInvoiceController;
use App\Http\Controllers\Api\V1\Admin\SeatingAreaController as AdminSeatingAreaController;
use App\Http\Controllers\Api\V1\Admin\ReservationCategoryController as AdminReservationCategoryController;
use App\Http\Controllers\Api\V1\CorporateMealController;
use App\Http\Controllers\Api\V1\SchoolController;
use App\Http\Controllers\Api\V1\SchoolMealController;
use App\Http\Controllers\Api\V1\SchoolStudentController;
use App\Http\Middleware\EnsureSchoolOrganisation;
use App\Http\Middleware\EnsureCorporateOrganisation;
use App\Http\Controllers\Api\V1\CustomerCateringController;
use App\Http\Controllers\Api\V1\DeliveryOrderController;
use App\Http\Controllers\Api\V1\MenuController;
use App\Http\Controllers\Api\V1\OrderController;
use App\Http\Controllers\Api\V1\PaymentController;
use App\Http\Controllers\Api\V1\Admin\AdminPaymentGatewayController;
use App\Http\Controllers\Api\V1\Admin\FinancialController;
use App\Http\Controllers\Api\V1\Admin\PaymentAllocationController;
use App\Http\Controllers\Api\V1\Admin\CustomerCreditController as AdminCustomerCreditController;
use App\Http\Controllers\Api\V1\Admin\DepositController as AdminDepositController;
use App\Http\Controllers\Api\V1\Admin\CommercialDocumentController;
use App\Http\Controllers\Api\V1\Admin\InvoicePaymentController;
use App\Http\Controllers\Api\V1\Admin\RefundController;
use App\Http\Controllers\Api\V1\Admin\CreditNoteController;
use App\Http\Controllers\Api\V1\Admin\CreditReversalController;
use App\Http\Controllers\Api\V1\Admin\DeploymentActionController;
use App\Http\Controllers\Api\V1\Admin\DeploymentController;
use App\Http\Controllers\Api\V1\Admin\DeploymentManagementController;
use App\Http\Controllers\Api\V1\Admin\DeploymentSettingsController;
use App\Http\Controllers\Api\V1\Admin\DeploymentEnvironmentController;
use App\Http\Controllers\Api\V1\Admin\DeploymentGitHubController;
use App\Http\Controllers\Api\V1\Admin\DeploymentRunController;
use App\Http\Controllers\Api\V1\DeploymentAgentController;
use App\Http\Controllers\Api\V1\Admin\CateringController as AdminCateringController;
use App\Http\Controllers\Api\V1\Admin\CorporateOrganisationController as AdminCorporateOrganisationController;
use App\Http\Controllers\Api\V1\Admin\CorporateOrderController as AdminCorporateOrderController;
use App\Http\Controllers\Api\V1\Admin\WeeklyMenuController as AdminWeeklyMenuController;
use App\Http\Controllers\Api\V1\Admin\AdminSchoolController;
use App\Http\Controllers\Api\V1\Admin\SchoolOrderController as AdminSchoolOrderController;
use App\Http\Controllers\Api\V1\Admin\ChatAdminController;
use App\Http\Controllers\Api\V1\PublicContentController;
use App\Http\Controllers\Api\V1\PublicDeliveryZoneController;
use App\Http\Controllers\Api\V1\TableQrController;
use App\Http\Middleware\EnsureCustomerAccount;
use App\Http\Middleware\EnsureCustomerFullyVerified;
use App\Http\Middleware\EnsureStaffAccount;
use App\Http\Middleware\EnsureOrganisationPermission;
use App\Http\Controllers\Api\V1\Admin\Inventory\InventoryReportController;
use App\Http\Controllers\Api\V1\Admin\Inventory\StockBatchController;
use App\Http\Controllers\Api\V1\Admin\Inventory\StockCatalogueController;
use App\Http\Controllers\Api\V1\Admin\Inventory\StockCountController;
use App\Http\Controllers\Api\V1\Admin\Inventory\StockItemController;
use App\Http\Controllers\Api\V1\Admin\Inventory\StockMovementController;
use App\Http\Controllers\Api\V1\Admin\Inventory\StockTransferController;
use App\Http\Controllers\Api\V1\Admin\Procurement\GoodsReceiptController;
use App\Http\Controllers\Api\V1\Admin\Procurement\ProcurementReportController;
use App\Http\Controllers\Api\V1\Admin\Procurement\PurchaseOrderController;
use App\Http\Controllers\Api\V1\Admin\Procurement\PurchaseRequisitionController;
use App\Http\Controllers\Api\V1\Admin\Procurement\SupplierController;
use App\Http\Controllers\Api\V1\Admin\Procurement\SupplierInvoiceController;
use App\Http\Controllers\Api\V1\Admin\Recipes\IngredientRequirementController;
use App\Http\Controllers\Api\V1\Admin\Recipes\ProductionIngredientIssueController;
use App\Http\Controllers\Api\V1\Admin\Recipes\RecipeCategoryController;
use App\Http\Controllers\Api\V1\Admin\Recipes\RecipeController;
use App\Http\Controllers\Api\V1\Admin\Recipes\RecipeVersionController;
use App\Http\Controllers\Api\V1\PublicDeploymentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Health check endpoint (Preserved from Phase 1)
    Route::get('/health', function () {
        return response()->json([
            'success' => true,
            'message' => 'Special Delicacies API is running.',
            'application' => 'Special Delicacies',
            'version' => '1.0.0',
        ]);
    });

    // Public Deployment Settings. The overview answers 404 while an
    // administrator has deployment management switched off; the availability
    // flag always answers so the footer and the page can react to the switch.
    Route::get('/deployment/availability', [PublicDeploymentController::class, 'availability'])->middleware('throttle:60,1');
    Route::get('/deployment/overview', [PublicDeploymentController::class, 'overview'])->middleware('throttle:60,1');

    // Signed check-in from the deployment agent package installed on a ServBay
    // machine or shared-hosting account. Authenticated by the environment's
    // HMAC secret, never by a session, and it cannot select a command.
    Route::post('/deployment-agent/heartbeat', [DeploymentAgentController::class, 'heartbeat'])
        ->middleware('throttle:deployment-agent');

    // Public Authentication (rate-limited: 5 attempts per minute per email+IP)
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/customers/register', [CustomerController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/customers/login', [CustomerController::class, 'login'])->middleware('throttle:5,1');
    Route::post('/auth/password/forgot', [PasswordRecoveryController::class, 'requestStaffEmail'])->middleware('throttle:password-recovery');
    Route::post('/auth/password/phone/forgot', [PasswordRecoveryController::class, 'requestStaffPhone'])->middleware('throttle:password-recovery');
    Route::post('/auth/password/reset', [PasswordRecoveryController::class, 'resetStaffEmail'])->middleware('throttle:10,1');
    Route::post('/auth/password/phone/reset', [PasswordRecoveryController::class, 'resetStaffPhone'])->middleware('throttle:10,1');
    Route::post('/customers/password/forgot', [PasswordRecoveryController::class, 'requestCustomerEmail'])->middleware('throttle:password-recovery');
    Route::post('/customers/password/phone/forgot', [PasswordRecoveryController::class, 'requestCustomerPhone'])->middleware('throttle:password-recovery');
    Route::post('/customers/password/reset', [PasswordRecoveryController::class, 'resetCustomerEmail'])->middleware('throttle:10,1');
    Route::post('/customers/password/phone/reset', [PasswordRecoveryController::class, 'resetCustomerPhone'])->middleware('throttle:10,1');
    // The PIN step: a correct six-digit PIN returns the short-lived token that the
    // reset endpoints above require. Nothing about the account is disclosed.
    Route::post('/auth/password/pin/verify', [PasswordRecoveryController::class, 'verifyStaffPin'])->middleware('throttle:10,1');
    Route::post('/customers/password/pin/verify', [PasswordRecoveryController::class, 'verifyCustomerPin'])->middleware('throttle:10,1');
    Route::post('/auth/password/email-code/reset', [PasswordRecoveryController::class, 'resetStaffEmailCode'])->middleware('throttle:10,1');
    Route::post('/customers/password/email-code/reset', [PasswordRecoveryController::class, 'resetCustomerEmailCode'])->middleware('throttle:10,1');

    // Two-factor authentication. Each request carries the opaque, single-purpose
    // challenge token that was created only after the password was verified; no
    // Sanctum session exists until the authenticator or recovery code is accepted.
    Route::post('/auth/2fa/enrollment/provision', [TwoFactorLoginController::class, 'provisionStaffEnrollment'])->middleware('throttle:10,1');
    Route::post('/auth/2fa/enrollment/confirm', [TwoFactorLoginController::class, 'confirmStaffEnrollment'])->middleware('throttle:two-factor');
    Route::post('/auth/2fa/verify', [TwoFactorLoginController::class, 'verifyStaff'])->middleware('throttle:two-factor');
    Route::post('/customers/login/two-factor', [TwoFactorLoginController::class, 'verifyCustomer'])->middleware('throttle:two-factor');

    // Passkeys (FIDO2/WebAuthn). The options endpoint issues a single-use
    // challenge; only an assertion verified on the backend can issue a session.
    // No identifier is required for a discoverable passkey.
    Route::post('/auth/passkeys/authentication/options', [PasskeyLoginController::class, 'options'])->middleware('throttle:passkey');
    Route::post('/auth/passkeys/authentication/verify', [PasskeyLoginController::class, 'verify'])->middleware('throttle:passkey');

    // Authenticated user endpoint (Preserved from Phase 1)
    Route::get('/user', function (Request $request) {
        return $request->user();
    })->middleware(['auth:sanctum', EnsureStaffAccount::class]);

    // Public / Customer Foundations
    Route::get('/menu', [MenuController::class, 'index']);
    Route::post('/contact', [ContactController::class, 'store']);

    // Phase 12: public event catering and one-off bulk-order enquiries.
    Route::get('/catering/options', [CateringController::class, 'options'])->middleware('throttle:60,1');
    Route::post('/catering/requests', [CateringController::class, 'store'])->middleware('throttle:10,1');
    Route::post('/catering/lookup', [CateringController::class, 'lookup'])->middleware('throttle:20,1');
    // Public tracking link carried by the catering e-mails: reference + phone.
    Route::post('/catering/track', [CateringController::class, 'track'])->middleware('throttle:20,1');
    Route::post('/catering/requests/{reference}/claim', [CateringController::class, 'claim'])->middleware('throttle:10,1');

    // Phase 15: public table, seating-area and whole-venue reservations.
    // Static paths are declared before the {reference} lookup.
    Route::get('/reservations/config', [ReservationController::class, 'config'])->middleware('throttle:120,1');
    Route::get('/reservations/availability', [ReservationController::class, 'availability'])->middleware('throttle:120,1');
    Route::get('/reservations/venue-calendar', [ReservationController::class, 'venueCalendar'])->middleware('throttle:120,1');
    Route::get('/reservations/venue-day', [ReservationController::class, 'venueDay'])->middleware('throttle:120,1');
    Route::post('/reservations/lookup', [ReservationController::class, 'lookup'])->middleware('throttle:10,1');
    Route::post('/reservations', [ReservationController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/reservations/{reference}', [ReservationController::class, 'show'])->middleware('throttle:60,1');
    Route::post('/reservations/{reference}/cancel', [ReservationController::class, 'cancel'])->middleware('throttle:10,1');
    Route::post('/reservations/{reference}/deposit', [ReservationController::class, 'deposit'])->middleware('throttle:10,1');
    Route::post('/reservations/{reference}/payment/verify', [ReservationController::class, 'verifyPayment'])->middleware('throttle:30,1');
    Route::get('/table-lookup/{token}', [TableQrController::class, 'resolve']);
    Route::post('/orders', [OrderController::class, 'store']);
    Route::get('/payment-options', [PaymentController::class, 'options']);
    Route::get('/payments/verify/{reference}', [PaymentController::class, 'verify'])->middleware('throttle:20,1');
    Route::get('/orders/track/{orderNumber}', [PaymentController::class, 'track'])->middleware('throttle:20,1');
    Route::post('/payments/paystack/webhook', [PaymentController::class, 'webhook'])->middleware('throttle:120,1');
    Route::post('/payments/{provider}/webhook', [PaymentController::class, 'providerWebhook'])->middleware('throttle:120,1');

    Route::middleware(['auth:sanctum', EnsureCustomerAccount::class])->prefix('customer')->group(function () {
        // Two-factor account security (customer self-service).
        Route::get('/security/two-factor', [TwoFactorSettingsController::class, 'status']);
        Route::post('/security/two-factor/start', [TwoFactorSettingsController::class, 'start'])->middleware('throttle:6,1');
        Route::post('/security/two-factor/confirm', [TwoFactorSettingsController::class, 'confirm'])->middleware('throttle:6,1');
        Route::post('/security/two-factor/recovery-codes', [TwoFactorSettingsController::class, 'regenerateRecoveryCodes'])->middleware('throttle:6,1');
        Route::post('/security/two-factor/disable', [TwoFactorSettingsController::class, 'disable'])->middleware('throttle:6,1');
        Route::get('/security/two-factor/devices', [TwoFactorSettingsController::class, 'devices']);
        Route::delete('/security/two-factor/devices/{device}', [TwoFactorSettingsController::class, 'revokeDevice'])->whereNumber('device')->middleware('throttle:20,1');
        Route::get('/security/events', [TwoFactorSettingsController::class, 'events']);
        // Passkey management (customer self-service).
        Route::get('/security/passkeys', [PasskeySettingsController::class, 'index']);
        Route::post('/security/passkeys/options', [PasskeySettingsController::class, 'options'])->middleware('throttle:6,1');
        Route::post('/security/passkeys', [PasskeySettingsController::class, 'store'])->middleware('throttle:10,1');
        Route::patch('/security/passkeys/{passkey}', [PasskeySettingsController::class, 'update'])->middleware('throttle:20,1');
        Route::delete('/security/passkeys/{passkey}', [PasskeySettingsController::class, 'destroy'])->middleware('throttle:10,1');
        Route::delete('/security/passkeys', [PasskeySettingsController::class, 'destroyAll'])->middleware('throttle:6,1');
        // Login devices, active sessions, login history and security alerts.
        // Every endpoint is scoped to the signed-in customer by the controller.
        Route::get('/security/devices', [SecurityDeviceController::class, 'index']);
        Route::get('/security/devices/{device}', [SecurityDeviceController::class, 'show'])->whereNumber('device');
        Route::patch('/security/devices/{device}', [SecurityDeviceController::class, 'update'])->whereNumber('device')->middleware('throttle:30,1');
        Route::post('/security/devices/{device}/block', [SecurityDeviceController::class, 'block'])->whereNumber('device')->middleware('throttle:10,1');
        Route::post('/security/devices/{device}/unblock', [SecurityDeviceController::class, 'unblock'])->whereNumber('device')->middleware('throttle:10,1');
        Route::get('/security/sessions', [SecuritySessionController::class, 'index']);
        Route::delete('/security/sessions/{session}', [SecuritySessionController::class, 'destroy'])->whereNumber('session')->middleware('throttle:30,1');
        Route::post('/security/sessions/revoke-others', [SecuritySessionController::class, 'revokeOthers'])->middleware('throttle:10,1');
        Route::post('/security/sessions/revoke-all', [SecuritySessionController::class, 'revokeAll'])->middleware('throttle:10,1');
        Route::get('/security/login-events', [SecurityLoginEventController::class, 'index']);
        Route::get('/security/login-events/{event}', [SecurityLoginEventController::class, 'show'])->whereNumber('event');
        Route::get('/security/alerts', [SecurityAlertController::class, 'index']);
        Route::post('/security/alerts/{alert}/acknowledge', [SecurityAlertController::class, 'acknowledge'])->whereNumber('alert')->middleware('throttle:60,1');
        Route::get('/profile', [CustomerController::class, 'profile']);
        // Throttled: the phone-ownership refusal distinguishes a verified number
        // from an unverified one, so the endpoint must not answer at full rate.
        Route::patch('/profile', [CustomerController::class, 'updateProfile'])->middleware('throttle:20,1');
        // Customer-only password policy (minimum 10, confirmed) and avatar media.
        Route::post('/profile/password', [CustomerController::class, 'changePassword'])->middleware('throttle:10,1');
        Route::post('/profile/avatar', [CustomerController::class, 'uploadAvatar'])->middleware('throttle:20,1');
        Route::delete('/profile/avatar', [CustomerController::class, 'removeAvatar'])->middleware('throttle:20,1');
        // Which organisation portals this account may actually use.
        Route::get('/portals', [CustomerPortalController::class, 'index']);
        Route::get('/addresses', [CustomerAddressController::class, 'index']);
        Route::post('/addresses', [CustomerAddressController::class, 'store'])->middleware('throttle:30,1');
        Route::patch('/addresses/{address}', [CustomerAddressController::class, 'update']);
        Route::delete('/addresses/{address}', [CustomerAddressController::class, 'destroy']);
        Route::post('/addresses/{address}/default', [CustomerAddressController::class, 'setDefault']);
        Route::get('/orders', [CustomerController::class, 'orders']);
        // Phase 18: notification centre, communication history and channel preferences.
        Route::get('/notifications/preferences', [CustomerNotificationController::class, 'preferences']);
        Route::patch('/notifications/preferences', [CustomerNotificationController::class, 'updatePreferences'])->middleware('throttle:30,1');
        Route::get('/notifications', [CustomerNotificationController::class, 'index']);
        Route::post('/notifications/read-all', [CustomerNotificationController::class, 'markAllRead'])->middleware('throttle:60,1');
        Route::post('/notifications/bulk-delete', [CustomerNotificationController::class, 'bulkDestroy'])->middleware('throttle:30,1');
        Route::get('/notifications/{notification}', [CustomerNotificationController::class, 'show'])->whereNumber('notification');
        Route::post('/notifications/{notification}/read', [CustomerNotificationController::class, 'markRead'])->whereNumber('notification')->middleware('throttle:120,1');
        Route::delete('/notifications/{notification}', [CustomerNotificationController::class, 'destroy'])->whereNumber('notification')->middleware('throttle:60,1');

        // Phase 20: the customer's own loyalty balance and history, internal
        // feedback (C2: signed-in customers only) and marketing consent, which is
        // separate from the transactional notification preferences above.
        Route::get('/loyalty', [CustomerLoyaltyController::class, 'summary']);
        Route::get('/loyalty/history', [CustomerLoyaltyController::class, 'history']);
        Route::get('/feedback', [CustomerFeedbackController::class, 'index']);
        Route::post('/feedback', [CustomerFeedbackController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/marketing-consent', [CustomerMarketingConsentController::class, 'show']);
        Route::patch('/marketing-consent', [CustomerMarketingConsentController::class, 'update'])->middleware('throttle:30,1');

        Route::post('/logout', [CustomerController::class, 'logout']);
        Route::post('/verification/{channel}/request', [AccountVerificationController::class, 'requestCustomer'])->middleware('throttle:5,1');
        Route::post('/verification/{channel}/verify', [AccountVerificationController::class, 'verifyCustomer'])->middleware('throttle:10,1');

        // Phase 15: a customer's own reservations. Reservation management does
        // not require full verification — guests can book without an account.
        Route::get('/reservations', [CustomerReservationController::class, 'index']);
        Route::get('/reservations/{reference}', [CustomerReservationController::class, 'show']);
        Route::post('/reservations/{reference}/cancel', [CustomerReservationController::class, 'cancel'])->middleware('throttle:10,1');
        Route::post('/reservations/{reference}/modification-request', [CustomerReservationController::class, 'requestModification'])->middleware('throttle:10,1');
        Route::post('/reservations/{reference}/deposit', [CustomerReservationController::class, 'deposit'])->middleware('throttle:10,1');
        Route::post('/reservations/{reference}/payment/verify', [CustomerReservationController::class, 'verifyPayment'])->middleware('throttle:30,1');
        // Reservation-specific invoice: retrieval, acceptance and payment. The
        // controller scopes every lookup to this customer's own booking.
        Route::get('/reservations/{reference}/invoice', [CustomerReservationInvoiceController::class, 'show']);
        Route::post('/reservations/{reference}/invoice/accept', [CustomerReservationInvoiceController::class, 'accept'])->middleware('throttle:20,1');
        Route::post('/reservations/{reference}/invoice/payment', [CustomerReservationInvoiceController::class, 'pay'])->middleware('throttle:20,1');
        Route::get('/reservations/{reference}/invoice/payment/verify', [CustomerReservationInvoiceController::class, 'verify'])->middleware('throttle:30,1');
        // Full customer features require a verified email address AND telephone
        // number; the gate is enforced here so it cannot be bypassed from the UI.
        Route::middleware(EnsureCustomerFullyVerified::class)->group(function () {
            Route::get('/catering', [CustomerCateringController::class, 'index']);
            Route::post('/catering', [CustomerCateringController::class, 'store'])->middleware('throttle:10,1');
            Route::get('/catering/{reference}', [CustomerCateringController::class, 'show']);
            Route::post('/catering/{reference}/approve', [CustomerCateringController::class, 'approve'])->middleware('throttle:10,1');
            Route::post('/catering/{reference}/decline', [CustomerCateringController::class, 'decline'])->middleware('throttle:10,1');
            // The customer's answer to a restaurant clarification.
            Route::post('/catering/{reference}/clarifications', [CustomerCateringController::class, 'reply'])->middleware('throttle:20,1');

            // Phase 13: corporate weekly menus, weekly meal orders and approvals.
            // Corporate-only: a school organisation returns 404 before any
            // permission check, so the corporate surface cannot be reached by a
            // school representative who happens to hold a matching role.
            Route::get('/corporate', [CorporateMealController::class, 'dashboard']);
            Route::middleware(EnsureCorporateOrganisation::class)->prefix('organisations/{organisation}')->group(function () {
                // Phase 18: organisation-scoped notification history for its representatives.
                Route::get('/notifications', [CustomerNotificationController::class, 'organisationIndex'])
                    ->middleware(EnsureOrganisationPermission::class.':view');
                Route::get('/weekly-menus', [CorporateMealController::class, 'weeklyMenus'])
                    ->middleware(EnsureOrganisationPermission::class.':weekly_menus.view');
                Route::get('/weekly-menus/{weeklyMenu}', [CorporateMealController::class, 'weeklyMenu'])
                    ->middleware(EnsureOrganisationPermission::class.':weekly_menus.view');
                Route::get('/corporate-orders', [CorporateMealController::class, 'index'])
                    ->middleware(EnsureOrganisationPermission::class.':orders.view');
                Route::post('/corporate-orders', [CorporateMealController::class, 'store'])
                    ->middleware([EnsureOrganisationPermission::class.':orders.place', 'throttle:20,1']);
                Route::get('/corporate-orders/{reference}', [CorporateMealController::class, 'show'])
                    ->middleware(EnsureOrganisationPermission::class.':orders.view');
                Route::post('/corporate-orders/{reference}/approve', [CorporateMealController::class, 'approve'])
                    ->middleware([EnsureOrganisationPermission::class.':orders.approve', 'throttle:20,1']);
                Route::post('/corporate-orders/{reference}/reject', [CorporateMealController::class, 'reject'])
                    ->middleware([EnsureOrganisationPermission::class.':orders.approve', 'throttle:20,1']);
                Route::post('/corporate-orders/{reference}/cancel', [CorporateMealController::class, 'cancel'])
                    ->middleware([EnsureOrganisationPermission::class.':orders.view', 'throttle:20,1']);
                // Optional bespoke quotation: the authorised representative
                // accepts, rejects or requests a revision of the issued quotation.
                Route::post('/corporate-orders/{reference}/quotation/respond', [CorporateMealController::class, 'respondQuotation'])
                    ->middleware([EnsureOrganisationPermission::class.':documents.accept', 'throttle:20,1']);
            });

            // Phase 14: school portal. Every route resolves the school through
            // EnsureOrganisationPermission, so a representative of one school can
            // never read or change another school's account.
            Route::get('/schools', [SchoolController::class, 'dashboard']);
            Route::prefix('organisations/{organisation}/school')->group(function () {
                Route::get('/', [SchoolController::class, 'show'])->middleware(EnsureOrganisationPermission::class.':view');
                Route::patch('/', [SchoolController::class, 'update'])->middleware([EnsureOrganisationPermission::class.':profile.update', 'throttle:30,1']);
                Route::post('/locations', [SchoolController::class, 'storeLocation'])->middleware([EnsureOrganisationPermission::class.':locations.manage', 'throttle:30,1']);
                Route::patch('/locations/{location}', [SchoolController::class, 'updateLocation'])->middleware([EnsureOrganisationPermission::class.':locations.manage', 'throttle:30,1']);
                Route::delete('/locations/{location}', [SchoolController::class, 'destroyLocation'])->middleware(EnsureOrganisationPermission::class.':locations.manage');
                Route::post('/representatives', [SchoolController::class, 'storeRepresentative'])->middleware([EnsureOrganisationPermission::class.':members.manage', 'throttle:10,1']);
                Route::patch('/representatives/{membership}/role', [SchoolController::class, 'updateRepresentativeRole'])->middleware(EnsureOrganisationPermission::class.':members.roles.manage');
                Route::patch('/representatives/{membership}/status', [SchoolController::class, 'updateRepresentativeStatus'])->middleware(EnsureOrganisationPermission::class.':members.manage');

                // Phase 14 (P14.3): meal groups, student records and dietary requirements.
                // School-only: a corporate organisation returns 404 before any permission check.
                Route::middleware(EnsureSchoolOrganisation::class)->group(function () {
                Route::get('/students', [SchoolStudentController::class, 'index'])->middleware(EnsureOrganisationPermission::class.':students.view');
                Route::post('/students', [SchoolStudentController::class, 'storeStudent'])->middleware([EnsureOrganisationPermission::class.':students.manage', 'throttle:30,1']);
                Route::patch('/students/{student}', [SchoolStudentController::class, 'updateStudent'])->whereNumber('student')->middleware([EnsureOrganisationPermission::class.':students.manage', 'throttle:30,1']);
                Route::delete('/students/{student}', [SchoolStudentController::class, 'destroyStudent'])->whereNumber('student')->middleware(EnsureOrganisationPermission::class.':students.manage');

                Route::post('/meal-groups', [SchoolStudentController::class, 'storeGroup'])->middleware([EnsureOrganisationPermission::class.':students.manage', 'throttle:30,1']);
                Route::patch('/meal-groups/{group}', [SchoolStudentController::class, 'updateGroup'])->whereNumber('group')->middleware([EnsureOrganisationPermission::class.':students.manage', 'throttle:30,1']);
                Route::delete('/meal-groups/{group}', [SchoolStudentController::class, 'destroyGroup'])->whereNumber('group')->middleware(EnsureOrganisationPermission::class.':students.manage');

                Route::get('/dietary', [SchoolStudentController::class, 'dietary'])->middleware(EnsureOrganisationPermission::class.':dietary.view');
                Route::post('/dietary/requirements', [SchoolStudentController::class, 'storeRequirement'])->middleware([EnsureOrganisationPermission::class.':dietary.manage', 'throttle:30,1']);
                Route::patch('/dietary/requirements/{requirement}', [SchoolStudentController::class, 'updateRequirement'])->whereNumber('requirement')->middleware([EnsureOrganisationPermission::class.':dietary.manage', 'throttle:30,1']);
                Route::delete('/dietary/requirements/{requirement}', [SchoolStudentController::class, 'destroyRequirement'])->whereNumber('requirement')->middleware(EnsureOrganisationPermission::class.':dietary.manage');
                Route::post('/dietary/students/{student}/requirements', [SchoolStudentController::class, 'storeStudentRequirement'])->whereNumber('student')->middleware([EnsureOrganisationPermission::class.':dietary.manage', 'throttle:30,1']);
                Route::patch('/dietary/students/{student}/requirements/{requirement}', [SchoolStudentController::class, 'updateStudentRequirement'])->whereNumber(['student', 'requirement'])->middleware([EnsureOrganisationPermission::class.':dietary.manage', 'throttle:30,1']);
                Route::delete('/dietary/students/{student}/requirements/{requirement}', [SchoolStudentController::class, 'destroyStudentRequirement'])->whereNumber(['student', 'requirement'])->middleware(EnsureOrganisationPermission::class.':dietary.manage');
                });

                // Phase 14 (P14.4/P14.5): school weekly menus and meal orders.
                // School-only and organisation-scoped: a representative of one
                // school can never read or change another school's order.
                Route::middleware(EnsureSchoolOrganisation::class)->group(function () {
                    Route::get('/weekly-menus', [SchoolMealController::class, 'weeklyMenus'])->middleware(EnsureOrganisationPermission::class.':weekly_menus.view');
                    Route::get('/weekly-menus/{weeklyMenu}', [SchoolMealController::class, 'weeklyMenu'])->middleware(EnsureOrganisationPermission::class.':weekly_menus.view');
                    Route::get('/orders', [SchoolMealController::class, 'index'])->middleware(EnsureOrganisationPermission::class.':orders.view');
                    Route::post('/orders', [SchoolMealController::class, 'store'])->middleware([EnsureOrganisationPermission::class.':orders.place', 'throttle:20,1']);
                    Route::get('/orders/{reference}', [SchoolMealController::class, 'show'])->middleware(EnsureOrganisationPermission::class.':orders.view');
                    Route::post('/orders/{reference}/approve', [SchoolMealController::class, 'approve'])->middleware([EnsureOrganisationPermission::class.':orders.approve', 'throttle:20,1']);
                    Route::post('/orders/{reference}/reject', [SchoolMealController::class, 'reject'])->middleware([EnsureOrganisationPermission::class.':orders.approve', 'throttle:20,1']);
                    Route::post('/orders/{reference}/cancel', [SchoolMealController::class, 'cancel'])->middleware([EnsureOrganisationPermission::class.':orders.view', 'throttle:20,1']);
                    Route::post('/orders/{reference}/quotation/respond', [SchoolMealController::class, 'respondQuotation'])->middleware([EnsureOrganisationPermission::class.':documents.accept', 'throttle:20,1']);
                });
            });

            Route::get('/quotations', [CustomerCommercialDocumentController::class, 'index'])->defaults('type', 'quotation');
            Route::get('/quotations/{commercialDocument}', [CustomerCommercialDocumentController::class, 'show'])->defaults('type', 'quotation');
            Route::get('/quotations/{commercialDocument}/history', [CustomerCommercialDocumentController::class, 'history'])->defaults('type', 'quotation');
            Route::post('/quotations/{commercialDocument}/accept', [CustomerCommercialDocumentController::class, 'accept'])->defaults('type', 'quotation');
            Route::post('/quotations/{commercialDocument}/decline', [CustomerCommercialDocumentController::class, 'decline'])->defaults('type', 'quotation');
            Route::get('/invoices', [CustomerCommercialDocumentController::class, 'index'])->defaults('type', 'invoice');
            Route::get('/invoices/{commercialDocument}', [CustomerCommercialDocumentController::class, 'show'])->defaults('type', 'invoice');
            Route::get('/invoices/{commercialDocument}/history', [CustomerCommercialDocumentController::class, 'history'])->defaults('type', 'invoice');
            Route::get('/invoices/{commercialDocument}/payment-schedule', [CustomerCommercialDocumentController::class, 'schedule'])->defaults('type', 'invoice');
            // Customer invoice payment: hosted online checkout (provider-verified
            // server-side) and a cash request that stays pending until staff confirm.
            Route::post('/invoices/{commercialDocument}/payment', [CustomerInvoicePaymentController::class, 'pay'])->defaults('type', 'invoice')->middleware('throttle:20,1');
            Route::get('/invoices/{commercialDocument}/payment/verify', [CustomerInvoicePaymentController::class, 'verify'])->defaults('type', 'invoice')->middleware('throttle:30,1');
            Route::post('/invoices/{commercialDocument}/cash-payment', [CustomerInvoicePaymentController::class, 'cash'])->defaults('type', 'invoice')->middleware('throttle:10,1');
            // Pay from the customer's own available credit balance (the existing
            // append-only credit ledger; no second wallet).
            Route::post('/invoices/{commercialDocument}/credit-payment', [CustomerInvoicePaymentController::class, 'credit'])->defaults('type', 'invoice')->middleware('throttle:20,1');
            // Phase 16: verified payment history and receipts for the customer's
            // own account and organisations where financial access is granted.
            Route::get('/payments', [CustomerPaymentController::class, 'index']);
            Route::get('/payments/{payment}/receipt', [CustomerPaymentController::class, 'receipt'])->whereNumber('payment');
            Route::get('/credit', [CustomerCreditController::class, 'index']);
            Route::get('/deposits', [CustomerDepositController::class, 'index']);
            Route::get('/deposits/options', [CustomerDepositController::class, 'options']);
            Route::post('/deposits', [CustomerDepositController::class, 'store'])->middleware('throttle:10,1');
            Route::get('/deposits/{reference}', [CustomerDepositController::class, 'show'])->middleware('throttle:60,1');
            Route::post('/deposits/{reference}/verify', [CustomerDepositController::class, 'verify'])->middleware('throttle:20,1');
        });
        Route::get('/invitations', [OrganisationInvitationController::class, 'inbox']);
        Route::post('/invitations/{invitation}/accept', [OrganisationInvitationController::class, 'accept']);

        Route::get('/organisations', [OrganisationController::class, 'index']);
        Route::post('/organisations', [OrganisationController::class, 'store'])->middleware('throttle:10,1');
        Route::prefix('organisations/{organisation}')->group(function () {
            Route::get('/', [OrganisationController::class, 'show'])->middleware(EnsureOrganisationPermission::class.':view');
            Route::patch('/', [OrganisationController::class, 'update'])->middleware(EnsureOrganisationPermission::class.':profile.update');
            Route::patch('/status', [OrganisationController::class, 'updateStatus'])->middleware(EnsureOrganisationPermission::class.':status.manage');
            Route::get('/members', [OrganisationController::class, 'members'])->middleware(EnsureOrganisationPermission::class.':members.view');
            // DEC-03: organisation order history, gated by the orders.view organisation permission.
            Route::get('/orders', [CustomerController::class, 'organisationOrders'])->middleware(EnsureOrganisationPermission::class.':orders.view');
            Route::get('/invitations', [OrganisationInvitationController::class, 'organisationIndex'])->middleware(EnsureOrganisationPermission::class.':members.manage');
            Route::post('/invitations', [OrganisationInvitationController::class, 'invite'])->middleware([EnsureOrganisationPermission::class.':members.manage', 'throttle:10,1']);
            Route::delete('/invitations/{invitation}', [OrganisationInvitationController::class, 'cancel'])->middleware(EnsureOrganisationPermission::class.':members.manage');
            Route::patch('/members/{membership}/role', [OrganisationController::class, 'updateMemberRole'])->middleware(EnsureOrganisationPermission::class.':members.roles.manage');
            Route::patch('/members/{membership}/financial-access', [OrganisationController::class, 'updateMemberFinancialAccess'])->middleware(EnsureOrganisationPermission::class.':members.roles.manage');
            Route::patch('/members/{membership}/status', [OrganisationController::class, 'updateMemberStatus'])->middleware(EnsureOrganisationPermission::class.':members.manage');

            // Phase 26: organisation representatives see their own contracts,
            // recurring plans and upcoming service occurrences, and confirm the
            // meal quantity where the organisation role allows it.
            Route::get('/contracts', [OrganisationContractController::class, 'index'])
                ->middleware(EnsureOrganisationPermission::class.':contracts.view');
            Route::get('/contracts/{contract}', [OrganisationContractController::class, 'show'])
                ->whereNumber('contract')
                ->middleware(EnsureOrganisationPermission::class.':contracts.view');
            Route::get('/recurring-occurrences', [OrganisationContractController::class, 'occurrences'])
                ->middleware(EnsureOrganisationPermission::class.':contracts.view');
            Route::post('/recurring-occurrences/{occurrence}/confirm', [OrganisationContractController::class, 'confirmQuantity'])
                ->whereNumber('occurrence')
                ->middleware([EnsureOrganisationPermission::class.':contracts.confirm', 'throttle:30,1']);
        });
    });

    // Visitor chat uses a random client-held capability; the server stores only its SHA-256 hash.
    Route::post('/chat/conversations', [ChatController::class, 'start'])->middleware('throttle:5,1');
    Route::get('/chat/availability', [ChatController::class, 'availability'])->middleware('throttle:60,1');
    Route::get('/chat/conversations/{publicId}/messages', [ChatController::class, 'messages'])->middleware('throttle:60,1');
    Route::post('/chat/conversations/{publicId}/receipts', [ChatController::class, 'acknowledge'])->middleware('throttle:120,1');
    Route::post('/chat/conversations/{publicId}/messages', [ChatController::class, 'send'])->middleware('throttle:20,1');
    Route::post('/chat/conversations/{publicId}/typing', [ChatController::class, 'typing'])->middleware('throttle:30,1');
    Route::get('/chat/conversations/{publicId}/messages/{messageId}/attachment', [ChatController::class, 'attachment'])->name('chat.visitor.attachment')->middleware('throttle:60,1');
    Route::get('/chat/conversations/{publicId}/messages/{messageId}/thumbnail', [ChatController::class, 'thumbnail'])->name('chat.visitor.thumbnail')->middleware('throttle:60,1');

    // Public delivery zones (no auth required — customers pick zone during checkout)
    Route::get('/delivery-zones', [PublicDeliveryZoneController::class, 'index']);

    // Public website content & branding
    Route::get('/content', [PublicContentController::class, 'index']);

    // Public "was this you?" confirmation page. The single-use, time-limited
    // token in the email link is validated on the backend; redeeming it never
    // creates an authenticated session.
    Route::get('/security/confirmations/{publicId}', [SecurityConfirmationController::class, 'show'])->middleware('throttle:30,1');
    Route::post('/security/confirmations/{publicId}', [SecurityConfirmationController::class, 'act'])->middleware('throttle:10,1');

    // Authenticated & Role/Permission Protected Endpoints. Staff accounts that
    // have not completed authenticator enrollment are restricted to the
    // enrollment, session and sign-out endpoints until they do.
    Route::middleware(['auth:sanctum', EnsureStaffAccount::class, \App\Http\Middleware\EnsureStaffTwoFactorEnrolled::class])->group(function () {
        // Maintenance actions that are not migrations or seeders. Migrations and
        // approved seeders live on the deployment controller below so that only
        // one path can change the schema.
        Route::post('/admin/deployment-actions/{action}', [DeploymentActionController::class, 'run'])
            ->where('action', 'optimize|optimize-clear|storage-link')
            ->middleware(['role:super-admin', 'deployment.enabled', 'throttle:deployment-actions']);

        // Deployment management. Every route answers 404 while an administrator
        // has the feature switched off, so a direct URL never reveals it.
        Route::middleware(['role:super-admin', 'deployment.enabled'])
            ->prefix('admin/deployment')
            ->group(function () {
                Route::get('/status', [DeploymentController::class, 'status'])->middleware('throttle:60,1');
                Route::post('/migrate', [DeploymentController::class, 'migrate'])->middleware('throttle:deployment-actions');
                Route::post('/seed', [DeploymentController::class, 'seed'])->middleware('throttle:deployment-actions');
                Route::get('/operations', [DeploymentController::class, 'operations'])->middleware('throttle:60,1');
            });

        // GitHub Sync & Build Manager. Every route needs a Super Administrator
        // and answers 404 while Deployment Management is switched off.
        Route::middleware(['role:super-admin', 'deployment.enabled'])
            ->prefix('admin/deployment-github')
            ->group(function () {
                Route::get('/', [DeploymentGitHubController::class, 'show'])->middleware('throttle:60,1');
                Route::put('/', [DeploymentGitHubController::class, 'update'])->middleware('throttle:deployment-settings');
                Route::post('/test', [DeploymentGitHubController::class, 'test'])->middleware('throttle:deployment-actions');
                Route::get('/status', [DeploymentGitHubController::class, 'status'])->middleware('throttle:60,1');
            });

        Route::middleware(['role:super-admin', 'deployment.enabled'])
            ->prefix('admin/deployment-environments')
            ->group(function () {
                Route::get('/', [DeploymentEnvironmentController::class, 'index'])->middleware('throttle:60,1');
                Route::post('/', [DeploymentEnvironmentController::class, 'store'])->middleware('throttle:deployment-settings');
                Route::put('/{environment}', [DeploymentEnvironmentController::class, 'update'])->middleware('throttle:deployment-settings');
                Route::delete('/{environment}', [DeploymentEnvironmentController::class, 'destroy'])->middleware('throttle:deployment-settings');
                Route::post('/{environment}/test', [DeploymentEnvironmentController::class, 'test'])->middleware('throttle:deployment-actions');
            });

        Route::middleware(['role:super-admin', 'deployment.enabled'])
            ->prefix('admin/deployment-runs')
            ->group(function () {
                Route::post('/sync', [DeploymentRunController::class, 'sync'])->middleware('throttle:deployment-runs');
                Route::post('/push', [DeploymentRunController::class, 'push'])->middleware('throttle:deployment-runs');
                Route::post('/build', [DeploymentRunController::class, 'build'])->middleware('throttle:deployment-runs');
                Route::post('/sync/stream', [DeploymentRunController::class, 'syncStream'])->middleware('throttle:deployment-runs');
                Route::post('/push/stream', [DeploymentRunController::class, 'pushStream'])->middleware('throttle:deployment-runs');
                Route::post('/build/stream', [DeploymentRunController::class, 'buildStream'])->middleware('throttle:deployment-runs');
                Route::get('/history', [DeploymentRunController::class, 'history'])->middleware('throttle:60,1');
                Route::get('/{operation}', [DeploymentRunController::class, 'show'])->middleware('throttle:120,1');
            });

        // Backend hosting URLs (APP_URL, CORS and Sanctum domains) shown on the
        // deployment control panel.
        Route::get('/admin/deployment-settings', [DeploymentSettingsController::class, 'show'])
            ->middleware(['role:super-admin', 'deployment.enabled', 'throttle:deployment-settings']);
        Route::put('/admin/deployment-settings', [DeploymentSettingsController::class, 'update'])
            ->middleware(['role:super-admin', 'deployment.enabled', 'throttle:deployment-settings']);

        // The Deployment Management visibility switch. Registered outside the
        // "deployment.enabled" middleware on purpose: switching the feature off
        // must never remove the administrator's ability to switch it back on.
        Route::get('/admin/deployment-management', [DeploymentManagementController::class, 'show'])
            ->middleware(['role:super-admin', 'throttle:deployment-settings']);
        Route::put('/admin/deployment-management', [DeploymentManagementController::class, 'update'])
            ->middleware(['role:super-admin', 'throttle:deployment-settings']);

        Route::post('/auth/verification/email/request', [AccountVerificationController::class, 'requestStaffEmail'])->middleware('throttle:5,1');
        Route::post('/auth/verification/email/verify', [AccountVerificationController::class, 'verifyStaffEmail'])->middleware('throttle:10,1');
        Route::post('/auth/verification/phone/request', [AccountVerificationController::class, 'requestStaffPhone'])->middleware('throttle:5,1');
        Route::post('/auth/verification/phone/verify', [AccountVerificationController::class, 'verifyStaffPhone'])->middleware('throttle:10,1');
        // Auth session endpoints
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        // Throttled for the same reason as the customer profile route: the
        // verified-number refusal is a lookup oracle if it answers at full rate.
        Route::post('/auth/profile', [AuthController::class, 'updateProfile'])->middleware('throttle:20,1');

        // Two-factor account security (staff self-service). These endpoints stay
        // reachable while enrollment is incomplete so the account can finish it.
        Route::get('/auth/two-factor', [TwoFactorSettingsController::class, 'status']);
        Route::post('/auth/two-factor/start', [TwoFactorSettingsController::class, 'start'])->middleware('throttle:6,1');
        Route::post('/auth/two-factor/confirm', [TwoFactorSettingsController::class, 'confirm'])->middleware('throttle:6,1');
        Route::post('/auth/two-factor/recovery-codes', [TwoFactorSettingsController::class, 'regenerateRecoveryCodes'])->middleware('throttle:6,1');
        Route::post('/auth/two-factor/disable', [TwoFactorSettingsController::class, 'disable'])->middleware('throttle:6,1');
        Route::get('/auth/two-factor/devices', [TwoFactorSettingsController::class, 'devices']);
        Route::delete('/auth/two-factor/devices/{device}', [TwoFactorSettingsController::class, 'revokeDevice'])->whereNumber('device')->middleware('throttle:20,1');
        Route::get('/auth/security/events', [TwoFactorSettingsController::class, 'events']);

        // Passkey management (staff self-service). Registration and revocation
        // require the account password plus the existing second factor.
        Route::get('/auth/passkeys', [PasskeySettingsController::class, 'index']);
        Route::post('/auth/passkeys/options', [PasskeySettingsController::class, 'options'])->middleware('throttle:6,1');
        Route::post('/auth/passkeys', [PasskeySettingsController::class, 'store'])->middleware('throttle:10,1');
        Route::patch('/auth/passkeys/{passkey}', [PasskeySettingsController::class, 'update'])->middleware('throttle:20,1');
        Route::delete('/auth/passkeys/{passkey}', [PasskeySettingsController::class, 'destroy'])->middleware('throttle:10,1');
        Route::delete('/auth/passkeys', [PasskeySettingsController::class, 'destroyAll'])->middleware('throttle:6,1');

        // Login devices, active sessions, login history and security alerts for
        // the signed-in staff account. Scoped to that account by the controller.
        Route::get('/auth/security/devices', [SecurityDeviceController::class, 'index']);
        Route::get('/auth/security/devices/{device}', [SecurityDeviceController::class, 'show'])->whereNumber('device');
        Route::patch('/auth/security/devices/{device}', [SecurityDeviceController::class, 'update'])->whereNumber('device')->middleware('throttle:30,1');
        Route::post('/auth/security/devices/{device}/block', [SecurityDeviceController::class, 'block'])->whereNumber('device')->middleware('throttle:10,1');
        Route::post('/auth/security/devices/{device}/unblock', [SecurityDeviceController::class, 'unblock'])->whereNumber('device')->middleware('throttle:10,1');
        Route::get('/auth/security/sessions', [SecuritySessionController::class, 'index']);
        Route::delete('/auth/security/sessions/{session}', [SecuritySessionController::class, 'destroy'])->whereNumber('session')->middleware('throttle:30,1');
        Route::post('/auth/security/sessions/revoke-others', [SecuritySessionController::class, 'revokeOthers'])->middleware('throttle:10,1');
        Route::post('/auth/security/sessions/revoke-all', [SecuritySessionController::class, 'revokeAll'])->middleware('throttle:10,1');
        Route::get('/auth/security/login-events', [SecurityLoginEventController::class, 'index']);
        Route::get('/auth/security/login-events/{event}', [SecurityLoginEventController::class, 'show'])->whereNumber('event');
        Route::get('/auth/security/alerts', [SecurityAlertController::class, 'index']);
        Route::post('/auth/security/alerts/{alert}/acknowledge', [SecurityAlertController::class, 'acknowledge'])->whereNumber('alert')->middleware('throttle:60,1');

        // Staff notification centre. Every endpoint is scoped to the signed-in
        // recipient by the controller; a staff member can never read or delete
        // another staff member's notification.
        Route::prefix('admin/notifications')->group(function () {
            Route::get('/', [AdminNotificationController::class, 'index']);
            Route::post('/read-all', [AdminNotificationController::class, 'markAllRead'])->middleware('throttle:60,1');
            Route::post('/bulk-delete', [AdminNotificationController::class, 'bulkDestroy'])->middleware('throttle:30,1');
            Route::get('/{notification}', [AdminNotificationController::class, 'show'])->whereNumber('notification');
            Route::post('/{notification}/read', [AdminNotificationController::class, 'markRead'])
                ->whereNumber('notification')->middleware('throttle:120,1');
            Route::delete('/{notification}', [AdminNotificationController::class, 'destroy'])
                ->whereNumber('notification')->middleware('throttle:60,1');
        });

        Route::prefix('admin/chat')->group(function () {
            Route::get('/settings', [ChatAdminController::class, 'settings'])->middleware('permission:chat.manage_settings');
            Route::put('/settings', [ChatAdminController::class, 'updateSettings'])->middleware('permission:chat.manage_settings');
            Route::post('/presence/heartbeat', [ChatAdminController::class, 'heartbeat'])->middleware('permission:chat.receive');
            Route::get('/eligible-staff', [ChatAdminController::class, 'eligibleStaff'])->middleware('permission:chat.assign,chat.reassign');
            Route::get('/conversations', [ChatAdminController::class, 'index'])->middleware('permission:chat.view_assigned,chat.view_all');
            Route::get('/conversations/{id}', [ChatAdminController::class, 'show'])->middleware('permission:chat.view_assigned,chat.view_all');
            Route::post('/conversations/{id}/receipts', [ChatAdminController::class, 'acknowledge'])->middleware(['permission:chat.view_assigned,chat.view_all', 'throttle:120,1']);
            Route::get('/conversations/{id}/audit', [ChatAdminController::class, 'audit'])->middleware('permission:chat.view_audit_logs');
            Route::post('/conversations/{id}/messages', [ChatAdminController::class, 'send'])->middleware('permission:chat.reply');
            Route::post('/conversations/{id}/typing', [ChatAdminController::class, 'typing'])->middleware('permission:chat.reply');
            Route::patch('/conversations/{id}/assignment', [ChatAdminController::class, 'assign'])->middleware('permission:chat.assign,chat.reassign');
            Route::patch('/conversations/{id}/close', [ChatAdminController::class, 'close'])->middleware('permission:chat.close');
            Route::patch('/conversations/{id}/reopen', [ChatAdminController::class, 'reopen'])->middleware('permission:chat.close');
            Route::delete('/messages/{messageId}', [ChatAdminController::class, 'destroyMessage'])->middleware('permission:chat.delete_message');
            Route::get('/messages/{messageId}/attachment', [ChatAdminController::class, 'attachment'])->name('chat.staff.attachment')->middleware('permission:chat.view_assigned,chat.view_all');
            Route::get('/messages/{messageId}/thumbnail', [ChatAdminController::class, 'thumbnail'])->name('chat.staff.thumbnail')->middleware('permission:chat.view_assigned,chat.view_all');
        });

        // Order management (Preserved from Phase 2 & Enhanced for Phase 7 Operations)
        Route::get('/orders', [OrderController::class, 'index'])
            ->middleware('permission:orders.view');
        Route::get('/orders/{id}', [OrderController::class, 'show'])
            ->middleware('permission:orders.view');
        Route::patch('/orders/{id}/status', [OrderController::class, 'updateStatus'])
            ->middleware('permission:orders.status.update,orders.confirm,orders.prepare,orders.ready,orders.deliver,orders.complete,orders.cancel');

        // Administrative Menu Price Management (Preserved from Phase 2; Waiters restricted)
        Route::put('/admin/menu/items/{id}/price', [MenuPriceController::class, 'update'])
            ->middleware('permission:menu.items.update_price,menu.price.edit,menu.manage');

        // Restaurant Settings (Preserved from Phase 2; Kitchen staff restricted)
        Route::get('/admin/settings', [RestaurantSettingController::class, 'index'])
            ->middleware('permission:settings.view,settings.manage');
        Route::put('/admin/settings', [RestaurantSettingController::class, 'update'])
            ->middleware('permission:settings.manage');
        Route::get('/admin/payment-gateway', [AdminPaymentGatewayController::class, 'show'])
            ->middleware('permission:settings.view,settings.manage');
        Route::put('/admin/payment-gateway', [AdminPaymentGatewayController::class, 'update'])
            ->middleware('permission:settings.manage');
        Route::get('/admin/payment-gateways', [AdminPaymentGatewayController::class, 'index'])
            ->middleware('permission:settings.view,settings.manage');
        Route::post('/admin/payment-gateways', [AdminPaymentGatewayController::class, 'store'])
            ->middleware('permission:settings.manage');
        Route::put('/admin/payment-gateways/{id}', [AdminPaymentGatewayController::class, 'updateRecord'])
            ->middleware('permission:settings.manage');
        Route::put('/admin/payment-gateways/{id}/default', [AdminPaymentGatewayController::class, 'setDefault'])
            ->middleware('permission:settings.manage');
        Route::delete('/admin/payment-gateways/{id}', [AdminPaymentGatewayController::class, 'destroy'])
            ->middleware('permission:settings.manage');

        // Administrator-controlled password-recovery delivery (email/SMS).
        Route::get('/admin/communication-settings', [AdminCommunicationSettingsController::class, 'index'])
            ->middleware('permission:settings.view,settings.manage');
        Route::put('/admin/communication-settings', [AdminCommunicationSettingsController::class, 'update'])
            ->middleware('permission:settings.manage');
        Route::post('/admin/communication-settings/test-email', [AdminCommunicationSettingsController::class, 'testEmail'])
            ->middleware('permission:settings.manage');
        Route::post('/admin/communication-settings/test-sms', [AdminCommunicationSettingsController::class, 'testSms'])
            ->middleware('permission:settings.manage');

        // Phase 8: Delivery Orders — Delivery Staff Operational Routes
        Route::prefix('delivery')->group(function () {
            Route::get('/orders', [DeliveryOrderController::class, 'index'])
                ->middleware('permission:delivery.orders.view,orders.view');
            Route::get('/orders/{id}', [DeliveryOrderController::class, 'show'])
                ->middleware('permission:delivery.orders.view,orders.view');
            Route::post('/orders/{id}/assign', [DeliveryOrderController::class, 'assign'])
                ->middleware('permission:delivery.orders.assign');
            Route::patch('/orders/{id}/status', [DeliveryOrderController::class, 'updateStatus'])
                ->middleware('permission:delivery.orders.dispatch,delivery.orders.deliver,orders.cancel');
            Route::post('/orders/{id}/confirm-payment', [DeliveryOrderController::class, 'confirmPayment'])
                ->middleware('permission:delivery.orders.deliver,orders.complete,orders.status.update');
        });

        // Phase 8: Admin Delivery Zone Management
        Route::prefix('admin/delivery-zones')->group(function () {
            Route::get('/', [DeliveryZoneController::class, 'index'])
                ->middleware('permission:delivery_zones.view,delivery_zones.manage');
            Route::post('/', [DeliveryZoneController::class, 'store'])
                ->middleware('permission:delivery_zones.manage');
            Route::get('/{id}', [DeliveryZoneController::class, 'show'])
                ->middleware('permission:delivery_zones.view,delivery_zones.manage');
            Route::put('/{id}', [DeliveryZoneController::class, 'update'])
                ->middleware('permission:delivery_zones.manage');
            Route::patch('/{id}/status', [DeliveryZoneController::class, 'toggleStatus'])
                ->middleware('permission:delivery_zones.manage');
            Route::delete('/{id}', [DeliveryZoneController::class, 'destroy'])
                ->middleware('permission:delivery_zones.manage');
        });

        // Phase 24: Delivery fleet administration. Driver profiles attach to
        // existing staff accounts; no credential or role is created here.
        Route::prefix('admin/fleet')->group(function () {
            Route::get('/dashboard', [DeliveryFleetController::class, 'dashboard'])
                ->middleware('permission:fleet.view');
            Route::get('/drivers', [DeliveryFleetController::class, 'drivers'])
                ->middleware('permission:fleet.view');
            Route::get('/driver-candidates', [DeliveryFleetController::class, 'candidates'])
                ->middleware('permission:fleet.manage_drivers');
            Route::post('/drivers', [DeliveryFleetController::class, 'storeDriver'])
                ->middleware('permission:fleet.manage_drivers');
            Route::put('/drivers/{driver}', [DeliveryFleetController::class, 'updateDriver'])
                ->whereNumber('driver')->middleware('permission:fleet.manage_drivers');
            Route::patch('/drivers/{driver}/status', [DeliveryFleetController::class, 'driverStatus'])
                ->whereNumber('driver')->middleware('permission:fleet.manage_drivers');
            Route::patch('/drivers/{driver}/availability', [DeliveryFleetController::class, 'driverAvailability'])
                ->whereNumber('driver')->middleware('permission:fleet.manage_availability');
            Route::get('/vehicles', [DeliveryFleetController::class, 'vehicles'])
                ->middleware('permission:fleet.view');
            Route::post('/vehicles', [DeliveryFleetController::class, 'storeVehicle'])
                ->middleware('permission:fleet.manage_vehicles');
            Route::put('/vehicles/{vehicle}', [DeliveryFleetController::class, 'updateVehicle'])
                ->whereNumber('vehicle')->middleware('permission:fleet.manage_vehicles');
        });

        // Phase 24: Dispatch command centre. Extends the Phase 17 dispatch lane.
        Route::prefix('admin/delivery')->group(function () {
            Route::get('/board', [DeliveryDispatchController::class, 'board'])
                ->middleware('permission:delivery.dispatch.view,deliveries.view');
            Route::post('/deliveries/{job}/assign', [DeliveryDispatchController::class, 'assign'])
                ->whereNumber('job')->middleware(['permission:delivery.dispatch.assign,delivery.dispatch.reassign', 'throttle:60,1']);
            Route::post('/deliveries/{job}/reassign', [DeliveryDispatchController::class, 'assign'])
                ->whereNumber('job')->middleware(['permission:delivery.dispatch.reassign', 'throttle:60,1']);
            Route::post('/deliveries/{job}/cancel-assignment', [DeliveryDispatchController::class, 'cancelAssignment'])
                ->whereNumber('job')->middleware(['permission:delivery.dispatch.cancel_assignment', 'throttle:60,1']);
            Route::get('/deliveries/{job}/cash', [DeliveryDispatchController::class, 'cashStatus'])
                ->whereNumber('job')->middleware('permission:deliveries.confirm_cash_collection,deliveries.view');
            Route::post('/deliveries/{job}/confirm-cash', [DeliveryDispatchController::class, 'confirmCash'])
                ->whereNumber('job')->middleware(['permission:deliveries.confirm_cash_collection', 'throttle:30,1']);
            Route::get('/exceptions', [DeliveryDispatchController::class, 'exceptions'])
                ->middleware('permission:deliveries.view');
            Route::patch('/exceptions/{exception}/resolve', [DeliveryDispatchController::class, 'resolveException'])
                ->whereNumber('exception')->middleware('permission:delivery.dispatch.manage');
            Route::get('/operations', [DeliveryDispatchController::class, 'operations'])
                ->middleware('permission:reports.delivery.view,deliveries.view');
        });

        // Phase 24: Driver delivery workspace. Own deliveries only, enforced on
        // every action as well as in the list query.
        Route::prefix('driver/deliveries')->group(function () {
            Route::get('/', [DriverWorkspaceController::class, 'board'])
                ->middleware('permission:driver.deliveries.view_own');
            Route::get('/{job}', [DriverWorkspaceController::class, 'show'])
                ->whereNumber('job')->middleware('permission:driver.deliveries.view_own');
            Route::post('/{job}/accept', [DriverWorkspaceController::class, 'accept'])
                ->whereNumber('job')->middleware(['permission:driver.deliveries.accept', 'throttle:60,1']);
            Route::post('/{job}/arrive', [DriverWorkspaceController::class, 'arrive'])
                ->whereNumber('job')->middleware(['permission:driver.deliveries.update', 'throttle:60,1']);
            Route::post('/{job}/collect', [DriverWorkspaceController::class, 'collect'])
                ->whereNumber('job')->middleware(['permission:driver.deliveries.collect', 'throttle:60,1']);
            Route::post('/{job}/start', [DriverWorkspaceController::class, 'start'])
                ->whereNumber('job')->middleware(['permission:driver.deliveries.update', 'throttle:60,1']);
            Route::post('/{job}/progress', [DriverWorkspaceController::class, 'progress'])
                ->whereNumber('job')->middleware(['permission:driver.deliveries.update', 'throttle:120,1']);
            Route::post('/{job}/complete', [DriverWorkspaceController::class, 'complete'])
                ->whereNumber('job')->middleware(['permission:driver.deliveries.complete', 'throttle:60,1']);
            Route::post('/{job}/exception', [DriverWorkspaceController::class, 'exception'])
                ->whereNumber('job')->middleware(['permission:driver.deliveries.report_exception', 'throttle:60,1']);
        });

        // Phase 7: Real-Time Operational Broadcasting & Reverb Service Monitor
        Route::prefix('admin/reverb')->group(function () {
            Route::get('/status', [ReverbController::class, 'status'])
                ->middleware('permission:reverb.monitor,settings.manage');
            Route::post('/start', [ReverbController::class, 'start'])
                ->middleware('permission:settings.manage');
            Route::post('/stop', [ReverbController::class, 'stop'])
                ->middleware('permission:settings.manage');
            Route::post('/restart', [ReverbController::class, 'restart'])
                ->middleware('permission:settings.manage');
            Route::post('/test-broadcast', [ReverbController::class, 'testBroadcast'])
                ->middleware('permission:reverb.monitor,settings.manage');
        });

        // Phase 4: Administrative Menu Overview & Statistics
        Route::get('/admin/menu/overview', [MenuOverviewController::class, 'index'])
            ->middleware('permission:menu.categories.view,menu.items.view,menu.manage');

        // Phase 4: Menu Categories Management
        Route::prefix('admin/menu/categories')->group(function () {
            Route::get('/', [MenuCategoryController::class, 'index'])
                ->middleware('permission:menu.categories.view,menu.manage');
            Route::post('/', [MenuCategoryController::class, 'store'])
                ->middleware('permission:menu.categories.create,menu.manage');
            Route::get('/{id}', [MenuCategoryController::class, 'show'])
                ->middleware('permission:menu.categories.view,menu.manage');
            Route::put('/{id}', [MenuCategoryController::class, 'update'])
                ->middleware('permission:menu.categories.update,menu.manage');
            Route::patch('/{id}/status', [MenuCategoryController::class, 'toggleStatus'])
                ->middleware('permission:menu.categories.update,menu.manage');
            Route::delete('/{id}', [MenuCategoryController::class, 'destroy'])
                ->middleware('permission:menu.categories.delete,menu.manage');
        });

        // Phase 4: Menu Items Management
        Route::prefix('admin/menu/items')->group(function () {
            Route::get('/', [MenuItemController::class, 'index'])
                ->middleware('permission:menu.items.view,menu.manage');
            Route::post('/', [MenuItemController::class, 'store'])
                ->middleware('permission:menu.items.create,menu.manage');
            Route::get('/{id}', [MenuItemController::class, 'show'])
                ->middleware('permission:menu.items.view,menu.manage');
            Route::post('/{id}', [MenuItemController::class, 'update'])
                ->middleware('permission:menu.items.update,menu.manage');
            Route::put('/{id}', [MenuItemController::class, 'update'])
                ->middleware('permission:menu.items.update,menu.manage');
            Route::patch('/{id}/availability', [MenuItemController::class, 'toggleAvailability'])
                ->middleware('permission:menu.items.update_availability,menu.manage');
            Route::delete('/{id}/image', [MenuItemController::class, 'removeImage'])
                ->middleware('permission:menu.items.upload_image,menu.manage');
            Route::delete('/{id}', [MenuItemController::class, 'destroy'])
                ->middleware('permission:menu.items.delete,menu.manage');
        });

        // Phase 5: Restaurant Table Management
        // IMPORTANT: /admin/tables/qr MUST come before /admin/tables/{id}
        Route::get('/admin/tables/qr', [AdminTableQrController::class, 'index'])
            ->middleware('permission:tables.qr.view,tables.manage');
        Route::get('/admin/tables', [RestaurantTableController::class, 'index'])
            ->middleware('permission:tables.view,tables.manage');
        Route::post('/admin/tables', [RestaurantTableController::class, 'store'])
            ->middleware('permission:tables.create,tables.manage');
        Route::get('/admin/tables/{id}', [RestaurantTableController::class, 'show'])
            ->middleware('permission:tables.view,tables.manage');
        Route::put('/admin/tables/{id}', [RestaurantTableController::class, 'update'])
            ->middleware('permission:tables.update,tables.manage');
        Route::patch('/admin/tables/{id}/status', [RestaurantTableController::class, 'toggleStatus'])
            ->middleware('permission:tables.update,tables.manage');
        Route::delete('/admin/tables/{id}', [RestaurantTableController::class, 'destroy'])
            ->middleware('permission:tables.delete,tables.manage');
        Route::get('/admin/tables/{tableId}/qr', [AdminTableQrController::class, 'show'])
            ->middleware('permission:tables.qr.view,tables.manage');
        Route::post('/admin/tables/{tableId}/qr/generate', [AdminTableQrController::class, 'generate'])
            ->middleware('permission:tables.qr.generate,tables.manage');
        Route::post('/admin/tables/{tableId}/qr/regenerate', [AdminTableQrController::class, 'regenerate'])
            ->middleware('permission:tables.qr.generate,tables.manage');
        Route::delete('/admin/tables/{tableId}/qr/revoke', [AdminTableQrController::class, 'revoke'])
            ->middleware('permission:tables.qr.revoke,tables.manage');
        Route::delete('/admin/tables/qr/{id}', [AdminTableQrController::class, 'destroy'])
            ->middleware('permission:tables.qr.revoke,tables.manage');

        // Phase 9: Central Administration Dashboard
        Route::get('/admin/dashboard/stats', [AdminDashboardController::class, 'stats'])
            ->middleware('permission:orders.view,staff.view,settings.view');
        Route::get('/admin/dashboard/analytics', [AdminDashboardController::class, 'analytics'])
            ->middleware('permission:orders.view,staff.view,settings.view');

        // Reservations, venue bookings and bulk orders on the dashboard. Each
        // section applies its own page's permissions, and amounts additionally
        // need that page's financial permission (see ServiceAccess).
        Route::get('/admin/dashboard/services', [ServiceOverviewController::class, 'summary']);
        Route::get('/admin/dashboard/services/{kind}', [ServiceOverviewController::class, 'index'])
            ->whereIn('kind', ['reservations', 'bookings', 'bulk']);
        Route::get('/admin/dashboard/services/{source}/{record}/payments', [ServiceOverviewController::class, 'payments'])
            ->whereIn('source', ['reservation', 'catering', 'corporate', 'school'])->whereNumber('record');

        // Phase 10A: financial management with explicit financial permissions.
        Route::prefix('admin/financials')->group(function () {
            Route::get('/snapshot', [FinancialController::class, 'snapshot'])
                ->middleware('permission:financials.view');
            Route::get('/reports', [FinancialController::class, 'snapshot'])
                ->middleware('permission:financials.reports.view');
            Route::get('/transactions', [FinancialController::class, 'transactions'])
                ->middleware('permission:financials.transactions.view');
            Route::get('/transactions/{id}', [FinancialController::class, 'showTransaction'])
                ->middleware('permission:financials.transactions.view');
            Route::get('/reconciliation', [FinancialController::class, 'transactions'])
                ->middleware('permission:financials.reconciliation.view');
            Route::get('/export.csv', [FinancialController::class, 'export'])
                ->middleware('permission:financials.reports.export');
            Route::get('/payment-allocations/payments', [PaymentAllocationController::class, 'payments'])
                ->middleware('permission:financials.allocations.view,financials.allocations.manage');
            Route::get('/payment-allocations/payments/{paymentId}', [PaymentAllocationController::class, 'payment'])
                ->middleware('permission:financials.allocations.view,financials.allocations.manage');
            Route::get('/payment-allocations/payments/{paymentId}/invoices', [PaymentAllocationController::class, 'invoices'])
                ->middleware('permission:financials.allocations.view,financials.allocations.manage');
            Route::get('/payment-allocations/invoices/{commercialDocument}/balance', [PaymentAllocationController::class, 'invoiceBalance'])
                ->middleware('permission:financials.invoice_balances.view,financials.allocations.view,financials.allocations.manage');
            Route::get('/payment-allocations/invoices/{commercialDocument}', [PaymentAllocationController::class, 'invoiceAllocations'])
                ->middleware('permission:financials.allocations.view,financials.allocations.manage');
            Route::post('/payment-allocations', [PaymentAllocationController::class, 'store'])
                ->middleware(['permission:financials.allocations.manage', 'throttle:30,1']);
            Route::post('/payment-allocations/preview', [PaymentAllocationController::class, 'preview'])
                ->middleware(['permission:financials.allocations.manage', 'throttle:60,1']);
            Route::get('/payment-allocations/history', [PaymentAllocationController::class, 'history'])
                ->middleware('permission:financials.allocations.view,financials.allocations.manage');
            Route::post('/payment-allocations/{paymentAllocation}/reverse', [PaymentAllocationController::class, 'reverse'])
                ->middleware(['permission:financials.allocations.reverse', 'throttle:20,1']);
        });

        // Phase 25: financial management records and reporting. Every endpoint
        // carries its own permission; the financial services enforce the rules
        // the OR-based middleware cannot express (category type, self-approval).
        Route::prefix('admin/financials')->group(function () {
            Route::get('/categories', [FinancialCategoryController::class, 'index'])
                ->middleware('permission:financials.categories.view');
            Route::post('/categories', [FinancialCategoryController::class, 'store'])
                ->middleware(['permission:financials.categories.income.manage,financials.categories.expense.manage', 'throttle:30,1']);
            Route::get('/categories/{category}', [FinancialCategoryController::class, 'show'])
                ->whereNumber('category')
                ->middleware('permission:financials.categories.view');
            Route::patch('/categories/{category}', [FinancialCategoryController::class, 'update'])
                ->whereNumber('category')
                ->middleware(['permission:financials.categories.income.manage,financials.categories.expense.manage', 'throttle:30,1']);
            Route::post('/categories/{category}/active', [FinancialCategoryController::class, 'setActive'])
                ->whereNumber('category')
                ->middleware(['permission:financials.categories.income.manage,financials.categories.expense.manage', 'throttle:30,1']);

            Route::get('/receivables/summary', [ReceivablesController::class, 'summary'])
                ->middleware('permission:financials.receivables.view');
            Route::get('/receivables/export.csv', [ReceivablesController::class, 'export'])
                ->middleware('permission:financials.receivables.view,financials.reports.export');
            Route::get('/receivables', [ReceivablesController::class, 'index'])
                ->middleware('permission:financials.receivables.view');
            Route::get('/receivables/{document}', [ReceivablesController::class, 'show'])
                ->whereNumber('document')
                ->middleware('permission:financials.receivables.view');

            Route::get('/payables/summary', [PayablesController::class, 'summary'])
                ->middleware('permission:financials.payables.view');
            Route::get('/payables/suppliers', [PayablesController::class, 'suppliers'])
                ->middleware('permission:financials.payables.view');
            Route::get('/payables/export.csv', [PayablesController::class, 'export'])
                ->middleware('permission:financials.payables.view,financials.reports.export');
            Route::get('/payables', [PayablesController::class, 'index'])
                ->middleware('permission:financials.payables.view');

            Route::get('/credit-limits', [CustomerCreditLimitController::class, 'index'])
                ->middleware('permission:financials.credit_limits.view,financials.credit_limits.set');
            Route::post('/credit-limits', [CustomerCreditLimitController::class, 'store'])
                ->middleware(['permission:financials.credit_limits.set', 'throttle:30,1']);
            Route::get('/credit-limits/{creditLimit}', [CustomerCreditLimitController::class, 'show'])
                ->whereNumber('creditLimit')
                ->middleware('permission:financials.credit_limits.view,financials.credit_limits.set');
            Route::post('/credit-limits/{creditLimit}/approve', [CustomerCreditLimitController::class, 'approve'])
                ->whereNumber('creditLimit')
                ->middleware(['permission:financials.credit_limits.approve', 'throttle:30,1']);
            Route::post('/credit-limits/{creditLimit}/reject', [CustomerCreditLimitController::class, 'reject'])
                ->whereNumber('creditLimit')
                ->middleware(['permission:financials.credit_limits.approve', 'throttle:30,1']);
            Route::post('/credit-limits/{creditLimit}/suspend', [CustomerCreditLimitController::class, 'suspend'])
                ->whereNumber('creditLimit')
                ->middleware(['permission:financials.credit_limits.approve', 'throttle:30,1']);
            Route::post('/credit-limits/{creditLimit}/remove', [CustomerCreditLimitController::class, 'remove'])
                ->whereNumber('creditLimit')
                ->middleware(['permission:financials.credit_limits.approve', 'throttle:30,1']);

            Route::get('/cost-centres', [CostCentreController::class, 'index'])
                ->middleware('permission:financials.cost_centres.view');
            Route::post('/cost-centres', [CostCentreController::class, 'store'])
                ->middleware(['permission:financials.cost_centres.manage', 'throttle:30,1']);
            Route::get('/cost-centres/{costCentre}', [CostCentreController::class, 'show'])
                ->whereNumber('costCentre')
                ->middleware('permission:financials.cost_centres.view');
            Route::patch('/cost-centres/{costCentre}', [CostCentreController::class, 'update'])
                ->whereNumber('costCentre')
                ->middleware(['permission:financials.cost_centres.manage', 'throttle:30,1']);
            Route::post('/cost-centres/{costCentre}/active', [CostCentreController::class, 'setActive'])
                ->whereNumber('costCentre')
                ->middleware(['permission:financials.cost_centres.manage', 'throttle:30,1']);

            Route::get('/operational-summary', [OperationalSummaryController::class, 'index'])
                ->middleware('permission:financials.operational_summary.view');
            Route::get('/operational-summary/export.csv', [OperationalSummaryController::class, 'export'])
                ->middleware('permission:financials.operational_summary.view,financials.reports.export');
        });

        // Phase 26: service contracts, recurring meal plans and scheduled service
        // occurrences. Lifecycle, approval and idempotency rules are enforced by
        // the contract services; the middleware only proves the capability.
        Route::prefix('admin/contracts')->group(function () {
            Route::get('/', [ServiceContractController::class, 'index'])
                ->middleware('permission:contracts.view');
            Route::post('/', [ServiceContractController::class, 'store'])
                ->middleware(['permission:contracts.manage', 'throttle:30,1']);
            Route::get('/organisations', [ServiceContractController::class, 'organisations'])
                ->middleware('permission:contracts.view');
            Route::get('/{contract}', [ServiceContractController::class, 'show'])
                ->whereNumber('contract')
                ->middleware('permission:contracts.view');
            Route::patch('/{contract}', [ServiceContractController::class, 'update'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.manage', 'throttle:30,1']);
            Route::post('/{contract}/submit', [ServiceContractController::class, 'submit'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.manage', 'throttle:30,1']);
            Route::post('/{contract}/approve', [ServiceContractController::class, 'approve'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.approve', 'throttle:30,1']);
            Route::post('/{contract}/activate', [ServiceContractController::class, 'activate'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.approve', 'throttle:30,1']);
            Route::post('/{contract}/suspend', [ServiceContractController::class, 'suspend'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.approve', 'throttle:30,1']);
            Route::post('/{contract}/resume', [ServiceContractController::class, 'resume'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.approve', 'throttle:30,1']);
            Route::post('/{contract}/expire', [ServiceContractController::class, 'expire'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.approve', 'throttle:30,1']);
            Route::post('/{contract}/terminate', [ServiceContractController::class, 'terminate'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.approve', 'throttle:30,1']);
            Route::post('/{contract}/renew', [ServiceContractController::class, 'renew'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.manage', 'throttle:20,1']);
            Route::post('/{contract}/amendments', [ServiceContractController::class, 'storeAmendment'])
                ->whereNumber('contract')
                ->middleware(['permission:contracts.amend', 'throttle:30,1']);
            Route::post('/{contract}/amendments/{amendment}/approve', [ServiceContractController::class, 'approveAmendment'])
                ->whereNumber(['contract', 'amendment'])
                ->middleware(['permission:contracts.approve', 'throttle:30,1']);
            Route::post('/{contract}/amendments/{amendment}/reject', [ServiceContractController::class, 'rejectAmendment'])
                ->whereNumber(['contract', 'amendment'])
                ->middleware(['permission:contracts.approve', 'throttle:30,1']);
            Route::get('/{contract}/plans', [RecurringPlanController::class, 'forContract'])
                ->whereNumber('contract')
                ->middleware('permission:recurring_meals.view');
            Route::post('/{contract}/plans', [RecurringPlanController::class, 'store'])
                ->whereNumber('contract')
                ->middleware(['permission:recurring_meals.manage', 'throttle:30,1']);
        });

        Route::prefix('admin/recurring-plans')->group(function () {
            Route::get('/', [RecurringPlanController::class, 'index'])
                ->middleware('permission:recurring_meals.view');
            Route::get('/{plan}', [RecurringPlanController::class, 'show'])
                ->whereNumber('plan')
                ->middleware('permission:recurring_meals.view');
            Route::patch('/{plan}', [RecurringPlanController::class, 'update'])
                ->whereNumber('plan')
                ->middleware(['permission:recurring_meals.manage', 'throttle:30,1']);
            Route::post('/{plan}/activate', [RecurringPlanController::class, 'activate'])
                ->whereNumber('plan')
                ->middleware(['permission:recurring_meals.manage', 'throttle:30,1']);
            Route::post('/{plan}/pause', [RecurringPlanController::class, 'pause'])
                ->whereNumber('plan')
                ->middleware(['permission:recurring_meals.manage', 'throttle:30,1']);
            Route::post('/{plan}/resume', [RecurringPlanController::class, 'resume'])
                ->whereNumber('plan')
                ->middleware(['permission:recurring_meals.manage', 'throttle:30,1']);
            Route::post('/{plan}/complete', [RecurringPlanController::class, 'complete'])
                ->whereNumber('plan')
                ->middleware(['permission:recurring_meals.manage', 'throttle:30,1']);
            Route::post('/{plan}/terminate', [RecurringPlanController::class, 'terminate'])
                ->whereNumber('plan')
                ->middleware(['permission:recurring_meals.manage', 'throttle:30,1']);
            Route::post('/{plan}/generate', [RecurringPlanController::class, 'generate'])
                ->whereNumber('plan')
                ->middleware(['permission:recurring_meals.generate', 'throttle:20,1']);
            Route::get('/{plan}/occurrences', [RecurringPlanController::class, 'occurrences'])
                ->whereNumber('plan')
                ->middleware('permission:recurring_meals.view');
        });

        Route::prefix('admin/recurring-occurrences')->group(function () {
            Route::get('/', [RecurringOccurrenceController::class, 'index'])
                ->middleware('permission:recurring_meals.view');
            Route::post('/generate-orders', [RecurringOccurrenceController::class, 'generateForDate'])
                ->middleware(['permission:recurring_meals.generate', 'throttle:20,1']);
            Route::get('/{occurrence}', [RecurringOccurrenceController::class, 'show'])
                ->whereNumber('occurrence')
                ->middleware('permission:recurring_meals.view');
            Route::post('/{occurrence}/confirm', [RecurringOccurrenceController::class, 'confirm'])
                ->whereNumber('occurrence')
                ->middleware(['permission:recurring_meals.confirm', 'throttle:30,1']);
            Route::post('/{occurrence}/cancel', [RecurringOccurrenceController::class, 'cancel'])
                ->whereNumber('occurrence')
                ->middleware(['permission:recurring_meals.manage', 'throttle:30,1']);
            Route::post('/{occurrence}/generate-order', [RecurringOccurrenceController::class, 'generateOrder'])
                ->whereNumber('occurrence')
                ->middleware(['permission:recurring_meals.generate', 'throttle:20,1']);
        });

        Route::prefix('admin/customer-credit')->group(function () {
            Route::get('/receipts', [AdminCustomerCreditController::class, 'receipts'])->middleware('permission:financials.deposits.view,financials.deposits.manage');
            Route::get('/invoices', [AdminCustomerCreditController::class, 'invoices'])->middleware('permission:financials.customer_credit.view,financials.customer_credit.manage');
            Route::post('/receipts/{paymentId}/intent', [AdminCustomerCreditController::class, 'classify'])->middleware(['permission:financials.deposits.manage', 'throttle:20,1']);
            Route::get('/balances', [AdminCustomerCreditController::class, 'balances'])->middleware('permission:financials.customer_credit.view,financials.customer_credit.manage');
            Route::get('/ledger', [AdminCustomerCreditController::class, 'ledger'])->middleware('permission:financials.customer_credit.view,financials.customer_credit.manage');
            Route::post('/designations', [AdminCustomerCreditController::class, 'designate'])->middleware(['permission:financials.customer_credit.manage', 'throttle:20,1']);
            Route::post('/applications', [AdminCustomerCreditController::class, 'apply'])->middleware(['permission:financials.customer_credit.manage', 'throttle:20,1']);
        });

        Route::prefix('admin/deposits')->group(function () {
            Route::get('/', [AdminDepositController::class, 'index'])->middleware('permission:financials.deposits.view,financials.deposits.manage');
            Route::get('/payers', [AdminDepositController::class, 'payers'])->middleware('permission:financials.deposits.manage');
            Route::post('/', [AdminDepositController::class, 'store'])->middleware(['permission:financials.deposits.manage', 'throttle:20,1']);
            Route::get('/{deposit}', [AdminDepositController::class, 'show'])->whereNumber('deposit')->middleware('permission:financials.deposits.view,financials.deposits.manage');
            Route::post('/{deposit}/verify', [AdminDepositController::class, 'verify'])->whereNumber('deposit')->middleware(['permission:financials.deposits.manage', 'throttle:20,1']);
            Route::post('/{deposit}/reject', [AdminDepositController::class, 'reject'])->whereNumber('deposit')->middleware(['permission:financials.deposits.manage', 'throttle:20,1']);
        });

        // Stage 4C: Refunds
        Route::prefix('admin/financials/refunds')->group(function () {
            $viewRefunds = 'permission:financials.refunds.view,financials.refunds.initiate,financials.refunds.approve';
            Route::get('/eligible-payments', [RefundController::class, 'eligiblePayments'])
                ->middleware('permission:financials.refunds.view,financials.refunds.initiate');
            Route::get('/', [RefundController::class, 'index'])->middleware($viewRefunds);
            Route::post('/', [RefundController::class, 'store'])
                ->middleware(['permission:financials.refunds.initiate', 'throttle:20,1']);
            Route::get('/{refund}', [RefundController::class, 'show'])->middleware($viewRefunds);
            Route::post('/{refund}/approve', [RefundController::class, 'approve'])
                ->middleware(['permission:financials.refunds.approve', 'throttle:20,1']);
            Route::post('/{refund}/reject', [RefundController::class, 'reject'])
                ->middleware(['permission:financials.refunds.approve', 'throttle:20,1']);
            Route::post('/{refund}/submit', [RefundController::class, 'submit'])
                ->middleware(['permission:financials.refunds.approve', 'throttle:20,1']);
            Route::post('/{refund}/confirm', [RefundController::class, 'confirm'])
                ->middleware(['permission:financials.refunds.approve', 'throttle:20,1']);
            Route::post('/{refund}/reconcile', [RefundController::class, 'reconcile'])
                ->middleware(['permission:financials.refunds.approve', 'throttle:20,1']);
            Route::post('/{refund}/fail', [RefundController::class, 'fail'])
                ->middleware(['permission:financials.refunds.approve', 'throttle:20,1']);
        });

        // Stage 4C: Credit notes
        Route::prefix('admin/financials/credit-notes')->group(function () {
            $viewNotes = 'permission:financials.credit_notes.view,financials.credit_notes.create,financials.credit_notes.approve';
            Route::get('/eligible-invoices', [CreditNoteController::class, 'eligibleInvoices'])
                ->middleware('permission:financials.credit_notes.view,financials.credit_notes.create');
            Route::get('/', [CreditNoteController::class, 'index'])->middleware($viewNotes);
            Route::post('/', [CreditNoteController::class, 'store'])
                ->middleware(['permission:financials.credit_notes.create', 'throttle:20,1']);
            Route::get('/{creditNote}', [CreditNoteController::class, 'show'])->middleware($viewNotes);
            Route::post('/{creditNote}/issue', [CreditNoteController::class, 'issue'])
                ->middleware(['permission:financials.credit_notes.approve', 'throttle:20,1']);
            Route::post('/{creditNote}/void', [CreditNoteController::class, 'void'])
                ->middleware(['permission:financials.credit_notes.approve', 'throttle:20,1']);
        });

        // Stage 4C: Customer credit reversals
        Route::prefix('admin/financials/credit-reversals')->group(function () {
            $viewReversals = 'permission:financials.credit_reversals.view,financials.credit_reversals.initiate,financials.credit_reversals.approve';
            Route::get('/eligible', [CreditReversalController::class, 'eligible'])
                ->middleware('permission:financials.credit_reversals.view,financials.credit_reversals.initiate');
            Route::get('/', [CreditReversalController::class, 'index'])->middleware($viewReversals);
            Route::get('/{ledgerEntry}/preview', [CreditReversalController::class, 'preview'])->middleware($viewReversals);
            Route::post('/', [CreditReversalController::class, 'store'])
                ->middleware(['permission:financials.credit_reversals.initiate', 'throttle:20,1']);
            Route::post('/{creditReversal}/approve', [CreditReversalController::class, 'approve'])
                ->middleware(['permission:financials.credit_reversals.approve', 'throttle:20,1']);
            Route::post('/{creditReversal}/reject', [CreditReversalController::class, 'reject'])
                ->middleware(['permission:financials.credit_reversals.approve', 'throttle:20,1']);
        });

        // Phase 9: Staff & User Management
        Route::prefix('admin/staff')->group(function () {
            Route::get('/', [AdminStaffController::class, 'index'])
                ->middleware('permission:staff.view,staff.manage');
            Route::get('/roles', [AdminStaffController::class, 'assignableRoles'])
                ->middleware('permission:staff.manage');
            Route::post('/', [AdminStaffController::class, 'store'])
                ->middleware('permission:staff.manage');
            Route::get('/{id}', [AdminStaffController::class, 'show'])
                ->middleware('permission:staff.view,staff.manage');
            Route::put('/{id}', [AdminStaffController::class, 'update'])
                ->middleware('permission:staff.manage');
            Route::patch('/{id}/status', [AdminStaffController::class, 'toggleStatus'])
                ->middleware('permission:staff.manage');
            Route::post('/{id}/reset-password', [AdminStaffController::class, 'resetPassword'])
                ->middleware(['permission:staff.manage', 'throttle:10,1']);
            // Authorized, audited recovery for a lost authenticator. The secret
            // and recovery codes are never readable through these endpoints.
            Route::get('/{id}/two-factor', [AdminStaffSecurityController::class, 'show'])
                ->whereNumber('id')->middleware('permission:staff.manage');
            Route::post('/{id}/two-factor/reset', [AdminStaffSecurityController::class, 'reset'])
                ->whereNumber('id')->middleware(['permission:staff.manage', 'throttle:6,1']);
        });

        // Phase 9: Role & Permission Management
        Route::prefix('admin/roles')->group(function () {
            Route::get('/', [AdminRolePermissionController::class, 'index'])
                ->middleware('permission:roles.manage');
            Route::post('/', [AdminRolePermissionController::class, 'store'])
                ->middleware('permission:roles.manage');
            Route::put('/{id}', [AdminRolePermissionController::class, 'update'])
                ->middleware('permission:roles.manage');
            Route::delete('/{id}', [AdminRolePermissionController::class, 'destroy'])
                ->middleware('permission:roles.manage');
            Route::put('/{id}/permissions', [AdminRolePermissionController::class, 'updatePermissions'])
                ->middleware('permission:roles.manage');
        });
        Route::get('/admin/permissions', [AdminRolePermissionController::class, 'permissions'])
            ->middleware('permission:roles.manage');

        // Customer Support: administrative customer management.
        // Each capability has its own granular permission; financial figures are
        // additionally gated behind customers.view_financials.
        Route::prefix('admin/customers')->group(function () {
            Route::get('/', [AdminCustomerController::class, 'index'])
                ->middleware('permission:customers.view');
            Route::post('/', [AdminCustomerController::class, 'store'])
                ->middleware(['permission:customers.create', 'throttle:30,1']);
            Route::get('/{id}', [AdminCustomerController::class, 'show'])
                ->whereNumber('id')->middleware('permission:customers.view');
            Route::put('/{id}', [AdminCustomerController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:customers.update', 'throttle:30,1']);
            Route::get('/{id}/financials', [AdminCustomerController::class, 'financials'])
                ->whereNumber('id')->middleware('permission:customers.view_financials');
            Route::post('/{id}/archive', [AdminCustomerController::class, 'archive'])
                ->whereNumber('id')->middleware(['permission:customers.archive', 'throttle:20,1']);
            Route::post('/{id}/restore', [AdminCustomerController::class, 'restore'])
                ->whereNumber('id')->middleware(['permission:customers.restore', 'throttle:20,1']);
        });

        // Phase 20: customer CRM. Every endpoint carries its own `crm.*`
        // permission, and financial rows additionally require a financial grant.
        Route::prefix('admin/crm')->group(function () {
            Route::get('/segments', [CrmCustomerController::class, 'segments'])
                ->middleware('permission:crm.manage_segments');
            Route::get('/categories', [CrmCustomerController::class, 'categories'])
                ->middleware('permission:crm.view');
            Route::get('/customers', [CrmCustomerController::class, 'index'])
                ->middleware('permission:crm.view');
            Route::get('/customers/{id}', [CrmCustomerController::class, 'show'])
                ->whereNumber('id')->middleware('permission:crm.view');
            Route::get('/customers/{id}/history', [CrmCustomerController::class, 'history'])
                ->whereNumber('id')->middleware('permission:crm.view_customer_history');
            Route::post('/customers/{id}/categories', [CrmCustomerController::class, 'assignCategory'])
                ->whereNumber('id')->middleware(['permission:crm.manage_categories', 'throttle:30,1']);
            Route::delete('/customers/{id}/categories/{category}', [CrmCustomerController::class, 'removeCategory'])
                ->whereNumber('id')->middleware(['permission:crm.manage_categories', 'throttle:30,1']);
            Route::get('/customers/{id}/notes', [CrmCustomerController::class, 'notes'])
                ->whereNumber('id')->middleware('permission:crm.view');
            Route::post('/customers/{id}/notes', [CrmCustomerController::class, 'storeNote'])
                ->whereNumber('id')->middleware(['permission:crm.manage_notes', 'throttle:30,1']);
        });

        // Phase 20: internal customer feedback moderation (never published).
        Route::prefix('admin/customer-feedback')->group(function () {
            Route::get('/', [AdminCustomerFeedbackController::class, 'index'])
                ->middleware('permission:crm.view_feedback');
            Route::patch('/{id}', [AdminCustomerFeedbackController::class, 'moderate'])
                ->whereNumber('id')->middleware(['permission:crm.moderate_feedback', 'throttle:30,1']);
        });

        // Phase 20: loyalty programme configuration and ledger. Changing the
        // earning rate needs its own permission; reading the ledger needs another.
        Route::prefix('admin/loyalty')->group(function () {
            Route::get('/settings', [AdminLoyaltyController::class, 'settings'])
                ->middleware('permission:loyalty.view');
            Route::put('/settings', [AdminLoyaltyController::class, 'updateSettings'])
                ->middleware(['permission:loyalty.manage_program', 'throttle:20,1']);
            Route::get('/accounts', [AdminLoyaltyController::class, 'accounts'])
                ->middleware('permission:loyalty.view');
            Route::get('/accounts/{customer}', [AdminLoyaltyController::class, 'account'])
                ->whereNumber('customer')->middleware('permission:loyalty.view_ledger');
            Route::get('/rewards', [AdminLoyaltyRewardController::class, 'index'])
                ->middleware('permission:loyalty.manage_rewards');
            Route::post('/rewards', [AdminLoyaltyRewardController::class, 'store'])
                ->middleware(['permission:loyalty.manage_rewards', 'throttle:20,1']);
            Route::put('/rewards/{id}', [AdminLoyaltyRewardController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:loyalty.manage_rewards', 'throttle:20,1']);
        });

        // Phase 20: vouchers. V3 (owner approved) — a redemption is recorded and
        // never changes an order total or a gateway amount.
        Route::prefix('admin/vouchers')->group(function () {
            Route::get('/', [VoucherController::class, 'index'])
                ->middleware('permission:marketing.view,marketing.manage_vouchers');
            Route::post('/', [VoucherController::class, 'store'])
                ->middleware(['permission:marketing.manage_vouchers', 'throttle:20,1']);
            Route::post('/redemptions/{id}/reverse', [VoucherController::class, 'reverseRedemption'])
                ->whereNumber('id')->middleware(['permission:marketing.manage_vouchers', 'throttle:20,1']);
            Route::get('/{id}/redemptions', [VoucherController::class, 'redemptions'])
                ->whereNumber('id')->middleware('permission:marketing.view,marketing.manage_vouchers');
            Route::put('/{id}', [VoucherController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:marketing.manage_vouchers', 'throttle:20,1']);
            Route::post('/{id}/issue', [VoucherController::class, 'issue'])
                ->whereNumber('id')->middleware(['permission:marketing.manage_vouchers', 'throttle:20,1']);
        });

        // Phase 20: marketing consent and campaigns. Consent is recorded here and
        // is never read from the transactional notification preferences.
        Route::prefix('admin/marketing')->group(function () {
            Route::get('/consent', [MarketingController::class, 'consentIndex'])
                ->middleware('permission:marketing.view');
            Route::post('/consent/{customer}', [MarketingController::class, 'recordConsent'])
                ->whereNumber('customer')->middleware(['permission:marketing.manage_consent', 'throttle:30,1']);
            Route::get('/audience', [MarketingController::class, 'audience'])
                ->middleware('permission:marketing.manage_campaigns');
            Route::get('/campaigns', [MarketingController::class, 'campaigns'])
                ->middleware('permission:marketing.view,marketing.manage_campaigns');
            Route::post('/campaigns', [MarketingController::class, 'storeCampaign'])
                ->middleware(['permission:marketing.manage_campaigns', 'throttle:20,1']);
            Route::put('/campaigns/{id}', [MarketingController::class, 'updateCampaign'])
                ->whereNumber('id')->middleware(['permission:marketing.manage_campaigns', 'throttle:20,1']);
            Route::post('/campaigns/{id}/submit', [MarketingController::class, 'submitCampaign'])
                ->whereNumber('id')->middleware(['permission:marketing.manage_campaigns', 'throttle:20,1']);
            Route::post('/campaigns/{id}/approve', [MarketingController::class, 'approveCampaign'])
                ->whereNumber('id')->middleware(['permission:marketing.send_campaigns', 'throttle:20,1']);
            Route::post('/campaigns/{id}/send', [MarketingController::class, 'sendCampaign'])
                ->whereNumber('id')->middleware(['permission:marketing.send_campaigns', 'throttle:20,1']);
        });

        // Phase 9: Administrative Order Oversight
        Route::prefix('admin/orders')->group(function () {
            Route::get('/', [AdminOrderController::class, 'index'])
                ->middleware('permission:orders.view');
            Route::get('/{id}', [AdminOrderController::class, 'show'])
                ->middleware('permission:orders.view');
            Route::post('/{id}/confirm-payment', [AdminOrderController::class, 'confirmPayment'])
                ->middleware('permission:financials.payments.confirm_cash');
            Route::patch('/{id}/status', [AdminOrderController::class, 'updateStatus'])
                ->middleware('permission:orders.status.update,orders.confirm,orders.prepare,orders.ready,orders.deliver,orders.complete,orders.cancel');
        });

        Route::prefix('admin/commercial-documents')->group(function () {
            Route::get('/', [CommercialDocumentController::class, 'index'])->middleware('permission:commercial_documents.view');
            Route::post('/', [CommercialDocumentController::class, 'store'])->middleware('permission:commercial_documents.manage');
            Route::get('/{commercialDocument}', [CommercialDocumentController::class, 'show'])->middleware('permission:commercial_documents.view');
            Route::get('/{commercialDocument}/history', [CommercialDocumentController::class, 'history'])->middleware('permission:commercial_documents.view');
            Route::patch('/{commercialDocument}', [CommercialDocumentController::class, 'update'])->middleware('permission:commercial_documents.manage');
            Route::post('/{commercialDocument}/issue', [CommercialDocumentController::class, 'issue'])->middleware('permission:commercial_documents.issue');
            Route::post('/{commercialDocument}/cancel', [CommercialDocumentController::class, 'cancel'])->middleware('permission:commercial_documents.manage');
            Route::post('/{commercialDocument}/void', [CommercialDocumentController::class, 'void'])->middleware('permission:commercial_documents.void');
            Route::post('/{commercialDocument}/promote', [CommercialDocumentController::class, 'promote'])->middleware(['permission:commercial_documents.manage', 'throttle:30,1']);
            Route::get('/{commercialDocument}/payment-schedule', [CommercialDocumentController::class, 'paymentSchedule'])->middleware('permission:commercial_documents.view');
            Route::put('/{commercialDocument}/payment-schedule', [CommercialDocumentController::class, 'updatePaymentSchedule'])->middleware(['permission:commercial_documents.manage', 'throttle:30,1']);
        });

        // Customer invoice payments: read the canonical payment state and confirm
        // cash actually received. Cash confirmation reuses the existing
        // `financials.payments.confirm_cash` permission; a customer can never reach it.
        Route::prefix('admin/invoice-payments')->group(function () {
            Route::get('/pending-cash', [InvoicePaymentController::class, 'pendingCash'])
                ->middleware('permission:financials.payments.confirm_cash');
            Route::get('/invoices/{commercialDocument}', [InvoicePaymentController::class, 'show'])
                ->middleware('permission:commercial_documents.view,financials.view');
            Route::post('/{payment}/confirm-cash', [InvoicePaymentController::class, 'confirmCash'])
                ->middleware(['permission:financials.payments.confirm_cash', 'throttle:30,1']);
            // Staff-assisted payments: cash received at the desk, and credit the
            // payer holds. Each is gated by its own existing permission.
            Route::post('/invoices/{commercialDocument}/cash-payment', [InvoicePaymentController::class, 'recordCash'])
                ->middleware(['permission:financials.payments.confirm_cash', 'throttle:20,1']);
            Route::post('/invoices/{commercialDocument}/credit-payment', [InvoicePaymentController::class, 'applyCredit'])
                ->middleware(['permission:financials.customer_credit.manage', 'throttle:20,1']);
        });

        // Phase 12: event catering and bulk-order administration.
        // Static paths are declared before the bound {cateringRequest} route.
        Route::prefix('admin/catering')->group(function () {
            $cateringView = 'permission:catering.requests.view,catering.orders.view,catering.production.view';
            Route::get('/summary', [AdminCateringController::class, 'summary'])->middleware('permission:catering.reports.view');
            Route::get('/production', [AdminCateringController::class, 'production'])->middleware('permission:catering.production.view,catering.orders.view');
            Route::get('/staff', [AdminCateringController::class, 'staff'])->middleware('permission:catering.requests.manage');
            Route::get('/', [AdminCateringController::class, 'index'])->middleware($cateringView);
            Route::get('/{cateringRequest}', [AdminCateringController::class, 'show'])->middleware($cateringView);
            Route::post('/{cateringRequest}/review', [AdminCateringController::class, 'review'])->middleware('permission:catering.requests.manage');
            Route::post('/{cateringRequest}/clarify', [AdminCateringController::class, 'clarify'])->middleware('permission:catering.requests.manage');
            Route::post('/{cateringRequest}/clarifications', [AdminCateringController::class, 'clarificationReply'])->middleware(['permission:catering.requests.manage', 'throttle:30,1']);
            Route::post('/{cateringRequest}/decline', [AdminCateringController::class, 'decline'])->middleware('permission:catering.requests.manage');
            Route::post('/{cateringRequest}/link-customer', [AdminCateringController::class, 'linkCustomer'])->middleware(['permission:catering.requests.manage', 'throttle:20,1']);
            Route::patch('/{cateringRequest}/internal', [AdminCateringController::class, 'internal'])->middleware('permission:catering.requests.manage');
            Route::post('/{cateringRequest}/quotation', [AdminCateringController::class, 'prepareQuotation'])->middleware(['permission:catering.quotations.manage', 'throttle:30,1']);
            Route::post('/{cateringRequest}/quotation/issue', [AdminCateringController::class, 'issueQuotation'])->middleware('permission:catering.quotations.manage');
            Route::post('/{cateringRequest}/invoice/issue', [AdminCateringController::class, 'issueInvoice'])->middleware('permission:catering.quotations.manage');
            Route::put('/{cateringRequest}/payment-schedule', [AdminCateringController::class, 'updateSchedule'])->middleware(['permission:catering.quotations.manage', 'throttle:30,1']);
            Route::get('/{cateringRequest}/readiness', [AdminCateringController::class, 'readiness'])->middleware('permission:catering.orders.view,catering.orders.confirm');
            Route::post('/{cateringRequest}/confirm', [AdminCateringController::class, 'confirm'])->middleware(['permission:catering.orders.confirm', 'throttle:20,1']);
            Route::post('/{cateringRequest}/cancel', [AdminCateringController::class, 'cancel'])->middleware(['permission:catering.fulfilment.manage', 'throttle:20,1']);
            Route::patch('/{cateringRequest}/production', [AdminCateringController::class, 'updatePlanning'])->middleware('permission:catering.production.manage');
            Route::post('/{cateringRequest}/stage', [AdminCateringController::class, 'advance'])->middleware(['permission:catering.fulfilment.manage', 'throttle:60,1']);
        });

        // Phase 13: corporate weekly menus and weekly meal orders.
        Route::prefix('admin/weekly-menus')->group(function () {
            $weeklyMenuView = 'permission:weekly_menus.view,weekly_menus.manage';
            Route::get('/options', [AdminWeeklyMenuController::class, 'options'])->middleware('permission:weekly_menus.manage');
            Route::get('/', [AdminWeeklyMenuController::class, 'index'])->middleware($weeklyMenuView);
            Route::post('/', [AdminWeeklyMenuController::class, 'store'])->middleware(['permission:weekly_menus.manage', 'throttle:30,1']);
            Route::get('/{weeklyMenu}', [AdminWeeklyMenuController::class, 'show'])->whereNumber('weeklyMenu')->middleware($weeklyMenuView);
            Route::put('/{weeklyMenu}', [AdminWeeklyMenuController::class, 'update'])->whereNumber('weeklyMenu')->middleware(['permission:weekly_menus.manage', 'throttle:30,1']);
            Route::post('/{weeklyMenu}/publish', [AdminWeeklyMenuController::class, 'publish'])->whereNumber('weeklyMenu')->middleware(['permission:weekly_menus.manage', 'throttle:20,1']);
            Route::post('/{weeklyMenu}/unpublish', [AdminWeeklyMenuController::class, 'unpublish'])->whereNumber('weeklyMenu')->middleware(['permission:weekly_menus.manage', 'throttle:20,1']);
            Route::post('/{weeklyMenu}/archive', [AdminWeeklyMenuController::class, 'archive'])->whereNumber('weeklyMenu')->middleware(['permission:weekly_menus.manage', 'throttle:20,1']);
            Route::delete('/{weeklyMenu}', [AdminWeeklyMenuController::class, 'destroy'])->whereNumber('weeklyMenu')->middleware('permission:weekly_menus.manage');
        });

        Route::prefix('admin/corporate-orders')->group(function () {
            $corporateView = 'permission:corporate_orders.view,corporate_orders.manage,corporate_orders.approve';
            Route::get('/staff', [AdminCorporateOrderController::class, 'staff'])->middleware('permission:corporate_orders.manage');
            Route::get('/', [AdminCorporateOrderController::class, 'index'])->middleware($corporateView);
            Route::get('/{corporateOrder}', [AdminCorporateOrderController::class, 'show'])->whereNumber('corporateOrder')->middleware($corporateView);
            Route::patch('/{corporateOrder}/internal', [AdminCorporateOrderController::class, 'updateInternal'])->whereNumber('corporateOrder')->middleware('permission:corporate_orders.manage');
            Route::post('/{corporateOrder}/invoice', [AdminCorporateOrderController::class, 'issueInvoice'])->whereNumber('corporateOrder')->middleware(['permission:corporate_orders.manage', 'throttle:20,1']);
            Route::post('/{corporateOrder}/sync-payment', [AdminCorporateOrderController::class, 'syncPayment'])->whereNumber('corporateOrder')->middleware(['permission:corporate_orders.manage', 'throttle:20,1']);
            // Optional bespoke quotation workflow on the existing commercial documents.
            Route::post('/{corporateOrder}/quotation', [AdminCorporateOrderController::class, 'prepareQuotation'])->whereNumber('corporateOrder')->middleware(['permission:corporate_orders.manage', 'throttle:30,1']);
            Route::post('/{corporateOrder}/quotation/issue', [AdminCorporateOrderController::class, 'issueQuotation'])->whereNumber('corporateOrder')->middleware(['permission:corporate_orders.manage', 'throttle:20,1']);
            Route::post('/{corporateOrder}/quotation/promote', [AdminCorporateOrderController::class, 'promoteQuotation'])->whereNumber('corporateOrder')->middleware(['permission:corporate_orders.manage', 'throttle:20,1']);
        });

        // Phase 13: staff management of the corporate approval policy.
        Route::prefix('admin/organisations')->group(function () {
            Route::get('/', [AdminCorporateOrganisationController::class, 'index'])->middleware('permission:corporate_orders.manage');
            // Read-only destination behind an organisation notification. Any staff
            // member who may read corporate orders may open the organisation the
            // notification names; editing the approval policy still needs manage.
            Route::get('/{organisation}', [AdminCorporateOrganisationController::class, 'show'])
                ->whereNumber('organisation')
                ->middleware(['permission:corporate_orders.view,corporate_orders.manage', 'throttle:60,1']);
            Route::put('/{organisation}/approval-policy', [AdminCorporateOrganisationController::class, 'updateApprovalPolicy'])
                ->whereNumber('organisation')->middleware(['permission:corporate_orders.manage', 'throttle:20,1']);
        });

        // Phase 14: school account administration.
        Route::prefix('admin/schools')->group(function () {
            $schoolView = 'permission:school_accounts.view,school_accounts.manage';
            Route::get('/options', [AdminSchoolController::class, 'options'])->middleware('permission:school_accounts.manage');
            Route::get('/', [AdminSchoolController::class, 'index'])->middleware($schoolView);
            Route::post('/', [AdminSchoolController::class, 'store'])->middleware(['permission:school_accounts.manage', 'throttle:20,1']);
            Route::get('/{organisation}', [AdminSchoolController::class, 'show'])->whereNumber('organisation')->middleware($schoolView);
            Route::patch('/{organisation}', [AdminSchoolController::class, 'update'])->whereNumber('organisation')->middleware(['permission:school_accounts.manage', 'throttle:30,1']);
            Route::patch('/{organisation}/status', [AdminSchoolController::class, 'updateStatus'])->whereNumber('organisation')->middleware(['permission:school_accounts.manage', 'throttle:20,1']);
            Route::post('/{organisation}/locations', [AdminSchoolController::class, 'storeLocation'])->whereNumber('organisation')->middleware(['permission:school_accounts.manage', 'throttle:30,1']);
            Route::patch('/{organisation}/locations/{location}', [AdminSchoolController::class, 'updateLocation'])->whereNumber(['organisation', 'location'])->middleware(['permission:school_accounts.manage', 'throttle:30,1']);
            Route::delete('/{organisation}/locations/{location}', [AdminSchoolController::class, 'destroyLocation'])->whereNumber(['organisation', 'location'])->middleware('permission:school_accounts.manage');
            Route::post('/{organisation}/representatives', [AdminSchoolController::class, 'storeRepresentative'])->whereNumber('organisation')->middleware(['permission:school_representatives.manage', 'throttle:10,1']);
            Route::patch('/{organisation}/representatives/{membership}/role', [AdminSchoolController::class, 'updateRepresentativeRole'])->whereNumber(['organisation', 'membership'])->middleware('permission:school_representatives.manage');
            Route::patch('/{organisation}/representatives/{membership}/status', [AdminSchoolController::class, 'updateRepresentativeStatus'])->whereNumber(['organisation', 'membership'])->middleware('permission:school_representatives.manage');
        });

        // Phase 14 (P14.5-P14.7): school weekly meal orders and kitchen production.
        Route::prefix('admin/school-orders')->group(function () {
            $schoolOrderView = 'permission:school_orders.view,school_orders.manage,school_orders.approve';
            Route::get('/production', [AdminSchoolOrderController::class, 'production'])->middleware('permission:school_orders.production.view');
            Route::get('/staff', [AdminSchoolOrderController::class, 'staff'])->middleware('permission:school_orders.manage');
            Route::get('/', [AdminSchoolOrderController::class, 'index'])->middleware($schoolOrderView);
            Route::get('/{schoolOrder}', [AdminSchoolOrderController::class, 'show'])->whereNumber('schoolOrder')->middleware($schoolOrderView);
            Route::patch('/{schoolOrder}/internal', [AdminSchoolOrderController::class, 'updateInternal'])->whereNumber('schoolOrder')->middleware('permission:school_orders.manage');
            Route::patch('/{schoolOrder}/occurrences/{day}', [AdminSchoolOrderController::class, 'updateOccurrence'])->whereNumber(['schoolOrder', 'day'])->middleware(['permission:school_orders.manage', 'throttle:60,1']);
            Route::post('/{schoolOrder}/invoice', [AdminSchoolOrderController::class, 'issueInvoice'])->whereNumber('schoolOrder')->middleware(['permission:school_orders.manage', 'throttle:20,1']);
            Route::post('/{schoolOrder}/sync-payment', [AdminSchoolOrderController::class, 'syncPayment'])->whereNumber('schoolOrder')->middleware(['permission:school_orders.manage', 'throttle:20,1']);
            Route::post('/{schoolOrder}/quotation', [AdminSchoolOrderController::class, 'prepareQuotation'])->whereNumber('schoolOrder')->middleware(['permission:school_orders.manage', 'throttle:30,1']);
            Route::post('/{schoolOrder}/quotation/issue', [AdminSchoolOrderController::class, 'issueQuotation'])->whereNumber('schoolOrder')->middleware(['permission:school_orders.manage', 'throttle:20,1']);
            Route::post('/{schoolOrder}/quotation/promote', [AdminSchoolOrderController::class, 'promoteQuotation'])->whereNumber('schoolOrder')->middleware(['permission:school_orders.manage', 'throttle:20,1']);
        });

        // Phase 17: unified production, packaging and dispatch operations.
        Route::prefix('admin/production')->group(function () {
            Route::get('/summary', [ProductionController::class, 'summary'])->middleware('permission:production.view');
            Route::get('/staff', [ProductionController::class, 'staff'])
                ->middleware('permission:production.manage,delivery.dispatch.assign');
            Route::get('/packaging', [ProductionController::class, 'packaging'])
                ->middleware('permission:production.packaging.view');
            Route::get('/dispatch', [ProductionController::class, 'dispatch'])
                ->middleware('permission:delivery.dispatch.view');
            Route::post('/generate', [ProductionController::class, 'generate'])
                ->middleware(['permission:production.manage', 'throttle:20,1']);
            Route::get('/', [ProductionController::class, 'index'])->middleware('permission:production.view');

            Route::get('/{job}/history', [ProductionController::class, 'history'])
                ->whereNumber('job')->middleware('permission:production.view');
            Route::get('/{job}/labels/{item}', [ProductionController::class, 'label'])
                ->whereNumber(['job', 'item'])->middleware('permission:production.packaging.view');
            Route::get('/{job}', [ProductionController::class, 'show'])
                ->whereNumber('job')->middleware('permission:production.view');

            Route::patch('/{job}/status', [ProductionController::class, 'updateStatus'])
                ->whereNumber('job')->middleware(['permission:production.update_status', 'throttle:120,1']);
            Route::post('/{job}/quality-check', [ProductionController::class, 'qualityCheck'])
                ->whereNumber('job')->middleware(['permission:production.update_status', 'throttle:60,1']);
            Route::patch('/{job}/assign', [ProductionController::class, 'assign'])
                ->whereNumber('job')->middleware(['permission:production.manage,production.assign_station', 'throttle:60,1']);
            Route::post('/{job}/acknowledge', [ProductionController::class, 'acknowledge'])
                ->whereNumber('job')->middleware(['permission:production.acknowledge_safety_warnings', 'throttle:60,1']);
            Route::post('/{job}/review', [ProductionController::class, 'review'])
                ->whereNumber('job')->middleware(['permission:production.manage', 'throttle:60,1']);
            Route::post('/{job}/dietary-change', [ProductionController::class, 'recordDietaryChange'])
                ->whereNumber('job')->middleware(['permission:production.manage', 'throttle:30,1']);
            Route::post('/{job}/packaging/start', [ProductionController::class, 'startPackaging'])
                ->whereNumber('job')->middleware(['permission:production.packaging.manage', 'throttle:60,1']);
            Route::post('/{job}/packaging/items/{item}/verify', [ProductionController::class, 'verifyItem'])
                ->whereNumber(['job', 'item'])->middleware(['permission:production.packaging.verify', 'throttle:120,1']);
            Route::post('/{job}/labels/reprint', [ProductionController::class, 'reprintLabels'])
                ->whereNumber('job')->middleware(['permission:production.labels.reprint', 'throttle:60,1']);
            Route::post('/{job}/labels', [ProductionController::class, 'generateLabels'])
                ->whereNumber('job')->middleware(['permission:production.labels.generate', 'throttle:60,1']);
            Route::post('/{job}/collect', [ProductionController::class, 'collect'])
                ->whereNumber('job')->middleware(['permission:production.update_status,production.packaging.manage', 'throttle:60,1']);
            Route::post('/{job}/dispatch/assign', [ProductionController::class, 'assignDispatch'])
                ->whereNumber('job')->middleware(['permission:delivery.dispatch.assign', 'throttle:60,1']);
            Route::patch('/{job}/dispatch/status', [ProductionController::class, 'updateDispatch'])
                ->whereNumber('job')->middleware(['permission:delivery.dispatch.update_status,delivery.dispatch.complete', 'throttle:120,1']);
        });

        // Phase 23: kitchen display and advanced kitchen operations. Every route
        // is permission-gated and every query is scoped to the viewer's existing
        // source-module permissions.
        Route::prefix('admin/kitchen')->group(function () {
            Route::get('/dashboard', [KitchenController::class, 'dashboard'])->middleware('permission:kitchen.view');
            Route::get('/queue', [KitchenController::class, 'queue'])->middleware('permission:kitchen.view');
            Route::get('/queue/{job}', [KitchenController::class, 'show'])
                ->whereNumber('job')->middleware('permission:kitchen.view');
            Route::get('/assigned', [KitchenController::class, 'assigned'])->middleware('permission:kitchen.view');
            Route::get('/staff', [KitchenController::class, 'staff'])->middleware('permission:kitchen.assign');

            Route::get('/stations', [KitchenController::class, 'stations'])->middleware('permission:kitchen.view');
            Route::post('/stations', [KitchenController::class, 'storeStation'])
                ->middleware(['permission:kitchen.stations.manage', 'throttle:30,1']);
            Route::patch('/stations/{station}', [KitchenController::class, 'updateStation'])
                ->whereNumber('station')->middleware(['permission:kitchen.stations.manage', 'throttle:60,1']);
            Route::put('/stations/{station}/categories', [KitchenController::class, 'stationCategories'])
                ->whereNumber('station')->middleware(['permission:kitchen.stations.manage', 'throttle:60,1']);
            Route::put('/stations/{station}/staff', [KitchenController::class, 'stationStaff'])
                ->whereNumber('station')->middleware(['permission:kitchen.assign', 'throttle:60,1']);
            Route::get('/stations/{station}/queue', [KitchenController::class, 'stationQueue'])
                ->whereNumber('station')->middleware('permission:kitchen.view');

            Route::post('/jobs/{job}/acknowledge', [KitchenController::class, 'acknowledge'])
                ->whereNumber('job')->middleware(['permission:kitchen.operate', 'throttle:120,1']);
            Route::post('/jobs/{job}/start', [KitchenController::class, 'start'])
                ->whereNumber('job')->middleware(['permission:kitchen.operate', 'throttle:120,1']);
            Route::post('/jobs/{job}/progress', [KitchenController::class, 'progress'])
                ->whereNumber('job')->middleware(['permission:kitchen.operate', 'throttle:120,1']);
            Route::post('/jobs/{job}/complete', [KitchenController::class, 'complete'])
                ->whereNumber('job')->middleware(['permission:kitchen.operate', 'throttle:120,1']);
            Route::post('/jobs/{job}/quality/submit', [KitchenController::class, 'submitQuality'])
                ->whereNumber('job')->middleware(['permission:kitchen.operate', 'throttle:120,1']);
            Route::post('/jobs/{job}/quality-check', [KitchenController::class, 'qualityCheck'])
                ->whereNumber('job')->middleware(['permission:kitchen.quality_check', 'throttle:60,1']);
            Route::post('/jobs/{job}/packaging/start', [KitchenController::class, 'startPackaging'])
                ->whereNumber('job')->middleware(['permission:kitchen.packaging', 'throttle:60,1']);
            Route::post('/jobs/{job}/packaging/complete', [KitchenController::class, 'completePackaging'])
                ->whereNumber('job')->middleware(['permission:kitchen.packaging', 'throttle:60,1']);
            Route::post('/jobs/{job}/ready', [KitchenController::class, 'markReady'])
                ->whereNumber('job')->middleware(['permission:kitchen.handover', 'throttle:60,1']);
            Route::post('/jobs/{job}/handover', [KitchenController::class, 'handover'])
                ->whereNumber('job')->middleware(['permission:kitchen.handover', 'throttle:60,1']);
            Route::patch('/jobs/{job}/assign', [KitchenController::class, 'assign'])
                ->whereNumber('job')->middleware(['permission:kitchen.assign', 'throttle:60,1']);

            Route::get('/batches', [KitchenController::class, 'batches'])->middleware('permission:kitchen.view');
            Route::post('/batches', [KitchenController::class, 'storeBatch'])
                ->middleware(['permission:kitchen.batches.manage', 'throttle:30,1']);
            Route::get('/batches/{batch}', [KitchenController::class, 'showBatch'])
                ->whereNumber('batch')->middleware('permission:kitchen.view');
            Route::post('/batches/{batch}/start', [KitchenController::class, 'startBatch'])
                ->whereNumber('batch')->middleware(['permission:kitchen.batches.manage', 'throttle:60,1']);
            Route::post('/batches/{batch}/complete', [KitchenController::class, 'completeBatch'])
                ->whereNumber('batch')->middleware(['permission:kitchen.batches.manage', 'throttle:60,1']);
            Route::post('/batches/{batch}/cancel', [KitchenController::class, 'cancelBatch'])
                ->whereNumber('batch')->middleware(['permission:kitchen.batches.manage', 'throttle:60,1']);

            Route::get('/alerts', [KitchenController::class, 'alerts'])->middleware('permission:kitchen.view');
            Route::post('/alerts/scan', [KitchenController::class, 'scanAlerts'])
                ->middleware(['permission:kitchen.alerts.manage', 'throttle:20,1']);
            Route::post('/alerts/{alert}/acknowledge', [KitchenController::class, 'acknowledgeAlert'])
                ->whereNumber('alert')->middleware(['permission:kitchen.alerts.manage', 'throttle:60,1']);

            Route::get('/history', [KitchenController::class, 'history'])->middleware('permission:kitchen.history.view');
        });

        // Phase 15: reservation administration, resources and deposit policy.
        Route::prefix('admin/reservations')->group(function () {
            $reservationView = 'permission:reservations.view,reservations.manage';
            Route::get('/settings', [AdminReservationController::class, 'settings'])->middleware($reservationView);
            Route::put('/settings', [AdminReservationController::class, 'updateSettings'])
                ->middleware(['permission:reservations.deposits.manage', 'throttle:30,1']);
            Route::get('/calendar', [AdminReservationController::class, 'calendar'])->middleware($reservationView);
            Route::get('/availability', [AdminReservationController::class, 'availability'])->middleware($reservationView);
            Route::get('/', [AdminReservationController::class, 'index'])->middleware($reservationView);
            Route::get('/{reservation}', [AdminReservationController::class, 'show'])
                ->whereNumber('reservation')->middleware($reservationView);
            Route::post('/{reservation}/approve', [AdminReservationController::class, 'approve'])
                ->whereNumber('reservation')->middleware(['permission:reservations.approve', 'throttle:30,1']);
            Route::post('/{reservation}/decline', [AdminReservationController::class, 'decline'])
                ->whereNumber('reservation')->middleware(['permission:reservations.approve', 'throttle:30,1']);
            Route::post('/{reservation}/confirm', [AdminReservationController::class, 'confirm'])
                ->whereNumber('reservation')->middleware(['permission:reservations.approve', 'throttle:30,1']);
            Route::post('/{reservation}/cancel', [AdminReservationController::class, 'cancel'])
                ->whereNumber('reservation')->middleware(['permission:reservations.cancel', 'throttle:30,1']);
            Route::post('/{reservation}/complete', [AdminReservationController::class, 'complete'])
                ->whereNumber('reservation')->middleware(['permission:reservations.manage', 'throttle:30,1']);
            Route::put('/{reservation}/deposit', [AdminReservationController::class, 'updateDeposit'])
                ->whereNumber('reservation')->middleware(['permission:reservations.deposits.manage', 'throttle:30,1']);

            // Reservation-specific invoice preparation, delivery and financial
            // history. Commercial-document permissions remain authoritative.
            Route::get('/{reservation}/invoice', [AdminReservationInvoiceController::class, 'show'])
                ->whereNumber('reservation')
                ->middleware(['permission:reservations.view', 'permission:reservations.financials.view', 'permission:commercial_documents.view']);
            Route::get('/{reservation}/invoice/history', [AdminReservationInvoiceController::class, 'history'])
                ->whereNumber('reservation')
                ->middleware(['permission:reservations.view', 'permission:reservations.financials.view', 'permission:commercial_documents.view']);
            Route::post('/{reservation}/invoice', [AdminReservationInvoiceController::class, 'store'])
                ->whereNumber('reservation')
                ->middleware(['permission:reservations.view', 'permission:reservations.financials.view', 'permission:commercial_documents.manage', 'throttle:30,1']);
            Route::post('/{reservation}/invoice/send', [AdminReservationInvoiceController::class, 'send'])
                ->whereNumber('reservation')
                ->middleware(['permission:reservations.view', 'permission:reservations.financials.view', 'permission:commercial_documents.issue', 'throttle:10,1']);
            Route::post('/{reservation}/invoice/void', [AdminReservationInvoiceController::class, 'void'])
                ->whereNumber('reservation')
                ->middleware(['permission:reservations.view', 'permission:reservations.financials.view', 'permission:commercial_documents.void', 'throttle:10,1']);
            Route::put('/{reservation}/price', [AdminReservationController::class, 'updatePrice'])
                ->whereNumber('reservation')->middleware(['permission:reservations.deposits.manage', 'throttle:30,1']);
            Route::put('/{reservation}/tables', [AdminReservationController::class, 'updateTables'])
                ->whereNumber('reservation')->middleware(['permission:reservations.manage', 'throttle:30,1']);
            Route::patch('/{reservation}/notes', [AdminReservationController::class, 'updateNotes'])
                ->whereNumber('reservation')->middleware(['permission:reservations.manage', 'throttle:30,1']);
        });

        Route::prefix('admin/seating-areas')->group(function () {
            $resourceView = 'permission:reservations.resources.manage,reservations.view';
            Route::get('/', [AdminSeatingAreaController::class, 'index'])->middleware($resourceView);
            Route::post('/', [AdminSeatingAreaController::class, 'store'])
                ->middleware(['permission:reservations.resources.manage', 'throttle:30,1']);
            Route::put('/{id}', [AdminSeatingAreaController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:reservations.resources.manage', 'throttle:30,1']);
            Route::patch('/{id}/status', [AdminSeatingAreaController::class, 'toggleStatus'])
                ->whereNumber('id')->middleware('permission:reservations.resources.manage');
            Route::post('/{id}/images', [AdminSeatingAreaController::class, 'storeImages'])
                ->whereNumber('id')->middleware(['permission:reservations.resources.manage', 'throttle:30,1']);
            Route::delete('/{id}/images/{imageId}', [AdminSeatingAreaController::class, 'destroyImage'])
                ->whereNumber('id')->whereNumber('imageId')->middleware('permission:reservations.resources.manage');
            Route::patch('/{id}/images/order', [AdminSeatingAreaController::class, 'reorderImages'])
                ->whereNumber('id')->middleware('permission:reservations.resources.manage');
            Route::delete('/{id}', [AdminSeatingAreaController::class, 'destroy'])
                ->whereNumber('id')->middleware('permission:reservations.resources.manage');
        });

        Route::prefix('admin/reservation-categories')->group(function () {
            Route::get('/', [AdminReservationCategoryController::class, 'index'])
                ->middleware('permission:reservations.view,reservations.deposits.manage');
            Route::put('/{id}', [AdminReservationCategoryController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:reservations.deposits.manage', 'throttle:30,1']);
        });

        // Phase 9: Restaurant Website Content Management
        Route::prefix('admin/content')->group(function () {
            Route::get('/', [AdminWebsiteContentController::class, 'index'])
                ->middleware('permission:content.manage,settings.view');
            Route::put('/', [AdminWebsiteContentController::class, 'update'])
                ->middleware('permission:content.manage');
            Route::post('/gallery-image', [AdminWebsiteContentController::class, 'uploadGalleryImage'])
                ->middleware('permission:content.manage');
            Route::post('/logo', [AdminWebsiteContentController::class, 'uploadLogo'])
                ->middleware('permission:content.manage,settings.manage');
            Route::post('/favicon', [AdminWebsiteContentController::class, 'uploadFavicon'])
                ->middleware('permission:content.manage,settings.manage');
            // Sample render of the shared branded e-mail templates. Never sends.
            Route::get('/email-preview/{template}', [AdminEmailPreviewController::class, 'show'])
                ->middleware('permission:content.manage,settings.view');
        });

        // Phase 9: Administrative Audit Trail
        Route::get('/admin/audit-logs', [AdminAuditLogController::class, 'index'])
            ->middleware('permission:audit.view,staff.manage');

        // Security monitoring. Every endpoint carries its own granular
        // permission: ordinary administrators are not granted these by default,
        // and raw IP addresses require the explicit sensitive permission.
        Route::prefix('admin/security')->group(function () {
            Route::get('/login-activity', [AdminSecurityLoginActivityController::class, 'index'])
                ->middleware('permission:security.login_activity.view');
            Route::get('/login-activity/{event}', [AdminSecurityLoginActivityController::class, 'show'])
                ->whereNumber('event')->middleware('permission:security.login_activity.view');

            Route::get('/sessions', [AdminSecuritySessionController::class, 'index'])
                ->middleware('permission:security.active_sessions.view');
            Route::delete('/sessions/{session}', [AdminSecuritySessionController::class, 'destroy'])
                ->whereNumber('session')
                ->middleware(['permission:security.sessions.revoke', 'throttle:30,1']);

            Route::get('/devices', [AdminSecurityDeviceController::class, 'index'])
                ->middleware('permission:security.devices.view');
            Route::get('/devices/{device}', [AdminSecurityDeviceController::class, 'show'])
                ->whereNumber('device')->middleware('permission:security.devices.view');

            Route::get('/alerts', [AdminSecurityAlertController::class, 'index'])
                ->middleware('permission:security.alerts.view');
            Route::post('/alerts/{alert}/review', [AdminSecurityAlertController::class, 'review'])
                ->whereNumber('alert')
                ->middleware(['permission:security.alerts.manage', 'throttle:30,1']);

            Route::get('/blocked-devices', [AdminSecurityBlockedDeviceController::class, 'index'])
                ->middleware('permission:security.devices.view');
        });

        // Phase 19: management reporting. Every endpoint carries its own
        // granular reporting permission. Exports require the report permission
        // AND reports.export (two middleware entries, so both must pass).
        // No role is granted these automatically except Super Admin.
        // Phase 27: AI-assisted forecasting and business intelligence. Every
        // endpoint is protected by its own intelligence permission; the
        // assistant re-checks each reporting tool's permission before it runs.
        Route::prefix('admin/intelligence')->group(function () {
            Route::get('/dashboard', [IntelligenceDashboardController::class, 'show'])
                ->middleware('permission:business_intelligence.dashboard.view');

            Route::post('/ingredient-forecast', [IntelligenceForecastController::class, 'ingredient'])
                ->middleware(['permission:forecasting.ingredients.view', 'throttle:20,1']);
            Route::get('/ingredient-forecast/export', [IntelligenceForecastController::class, 'exportIngredient'])
                ->middleware(['permission:forecasting.ingredients.view', 'permission:business_intelligence.forecasts.export']);

            Route::post('/production-forecast', [IntelligenceForecastController::class, 'production'])
                ->middleware(['permission:forecasting.production.view', 'throttle:20,1']);
            Route::get('/production-forecast/export', [IntelligenceForecastController::class, 'exportProduction'])
                ->middleware(['permission:forecasting.production.view', 'permission:business_intelligence.forecasts.export']);

            Route::post('/purchasing-suggestions', [IntelligenceForecastController::class, 'purchasing'])
                ->middleware(['permission:forecasting.purchasing.view', 'throttle:20,1']);
            Route::get('/purchasing-suggestions/export', [IntelligenceForecastController::class, 'exportPurchasing'])
                ->middleware(['permission:forecasting.purchasing.view', 'permission:business_intelligence.forecasts.export']);

            Route::get('/menu-planning', [MenuPlanningController::class, 'show'])
                ->middleware('permission:forecasting.menu.view');
            Route::get('/sales', [SalesInsightController::class, 'sales'])
                ->middleware('permission:business_intelligence.sales.view');
            Route::get('/profitability', [SalesInsightController::class, 'profitability'])
                ->middleware('permission:business_intelligence.profitability.view');
            Route::get('/reservations', [ReservationTrendController::class, 'reservations'])
                ->middleware('permission:business_intelligence.reservations.view');
            Route::get('/events', [ReservationTrendController::class, 'events'])
                ->middleware('permission:business_intelligence.events.view');

            Route::get('/anomalies', [IntelligenceAnomalyController::class, 'index'])
                ->middleware('permission:business_intelligence.anomalies.view');
            Route::post('/anomalies/{key}/acknowledge', [IntelligenceAnomalyController::class, 'acknowledge'])
                ->middleware(['permission:business_intelligence.anomalies.view', 'throttle:30,1']);

            // AI Culinary Intelligence: local and international menu research,
            // recipe guidance and a culinary question-and-answer workspace.
            // It reuses the assistant permission rather than inventing a new one.
            Route::get('/culinary/context', [CulinaryIntelligenceController::class, 'context'])
                ->middleware('permission:business_intelligence.ai_assistant.use');
            Route::post('/culinary/recommend', [CulinaryIntelligenceController::class, 'recommend'])
                ->middleware(['permission:business_intelligence.ai_assistant.use', 'throttle:20,1']);
            Route::post('/culinary/ask', [CulinaryIntelligenceController::class, 'ask'])
                ->middleware(['permission:business_intelligence.ai_assistant.use', 'throttle:30,1']);
            // A single reference recipe, rescaled to the requested cover count.
            // Read-only: it never edits a recipe or publishes a menu.
            Route::get('/culinary/recipes/{recipe}', [CulinaryIntelligenceController::class, 'recipe'])
                ->middleware(['permission:business_intelligence.ai_assistant.use', 'throttle:60,1']);

            Route::post('/assistant/ask', [ManagementAssistantController::class, 'ask'])
                ->middleware(['permission:business_intelligence.ai_assistant.use', 'throttle:20,1']);
            Route::get('/assistant/history', [ManagementAssistantController::class, 'history'])
                ->middleware('permission:business_intelligence.ai_assistant.use');
            Route::get('/assistant/status', [ManagementAssistantController::class, 'status'])
                ->middleware('permission:business_intelligence.ai_assistant.use');

            Route::get('/forecast-history', [IntelligenceForecastController::class, 'history'])
                ->middleware('permission:business_intelligence.view');
            Route::get('/forecast-history/{run}', [IntelligenceForecastController::class, 'showRun'])
                ->whereNumber('run')
                ->middleware('permission:business_intelligence.view');
            Route::get('/forecast-accuracy', [IntelligenceForecastController::class, 'accuracy'])
                ->middleware('permission:business_intelligence.view');
        });

        Route::prefix('admin/reports')->group(function () {
            Route::get('/overview', [ReportingController::class, 'overview'])
                ->middleware('permission:reports.dashboard.view');
            Route::get('/catering', [ReportingController::class, 'catering'])
                ->middleware('permission:reports.catering.view');
            Route::get('/corporate', [ReportingController::class, 'corporate'])
                ->middleware('permission:reports.corporate.view');
            Route::get('/school', [ReportingController::class, 'school'])
                ->middleware('permission:reports.school.view');
            Route::get('/production', [ReportingController::class, 'production'])
                ->middleware('permission:reports.production.view');
            Route::get('/delivery', [ReportingController::class, 'delivery'])
                ->middleware('permission:reports.delivery.view');
            Route::get('/reservations', [ReportingController::class, 'reservations'])
                ->middleware('permission:reports.reservations.view');
            Route::get('/quotations', [ReportingController::class, 'quotations'])
                ->middleware('permission:reports.quotations.view');
            Route::get('/receivables', [ReportingController::class, 'receivables'])
                ->middleware('permission:reports.receivables.view');
            Route::get('/payments', [ReportingController::class, 'payments'])
                ->middleware('permission:reports.payments.view');
            Route::get('/refunds', [ReportingController::class, 'refunds'])
                ->middleware('permission:reports.refunds.view');
            Route::get('/customers', [ReportingController::class, 'customers'])
                ->middleware('permission:reports.customers.view');
            Route::get('/exceptions', [ReportingController::class, 'exceptions'])
                ->middleware('permission:reports.exceptions.view');

            foreach ([
                'catering' => ['exportCatering', 'reports.catering.view'],
                'corporate' => ['exportCorporate', 'reports.corporate.view'],
                'school' => ['exportSchool', 'reports.school.view'],
                'production' => ['exportProduction', 'reports.production.view'],
                'delivery' => ['exportDelivery', 'reports.delivery.view'],
                'reservations' => ['exportReservations', 'reports.reservations.view'],
                'quotations' => ['exportQuotations', 'reports.quotations.view'],
                'receivables' => ['exportReceivables', 'reports.receivables.view'],
                'payments' => ['exportPayments', 'reports.payments.view'],
                'refunds' => ['exportRefunds', 'reports.refunds.view'],
                'customers' => ['exportCustomers', 'reports.customers.view'],
            ] as $report => [$method, $permission]) {
                Route::get('/'.$report.'/export.csv', [ReportingController::class, $method])
                    ->middleware(['permission:'.$permission, 'permission:reports.export']);
            }
        });

        // Phase 21: inventory, procurement and suppliers. Every endpoint carries
        // its own permission; separation of duties is enforced in the services
        // because the permission middleware is OR-based.
        Route::prefix('admin/inventory')->group(function () {
            Route::get('/catalogue/units', [StockCatalogueController::class, 'units'])
                ->middleware('permission:inventory.view');
            Route::get('/catalogue/items-for-selection', [StockCatalogueController::class, 'itemsForSelection'])
                ->middleware('permission:inventory.view');
            Route::get('/catalogue/categories', [StockCatalogueController::class, 'categories'])
                ->middleware('permission:inventory.view');
            Route::post('/catalogue/categories', [StockCatalogueController::class, 'storeCategory'])
                ->middleware(['permission:inventory.manage_items', 'throttle:30,1']);
            Route::put('/catalogue/categories/{id}', [StockCatalogueController::class, 'updateCategory'])
                ->whereNumber('id')->middleware(['permission:inventory.manage_items', 'throttle:30,1']);
            Route::get('/catalogue/locations', [StockCatalogueController::class, 'locations'])
                ->middleware('permission:inventory.view');
            Route::post('/catalogue/locations', [StockCatalogueController::class, 'storeLocation'])
                ->middleware(['permission:inventory.manage_locations', 'throttle:20,1']);
            Route::put('/catalogue/locations/{id}', [StockCatalogueController::class, 'updateLocation'])
                ->whereNumber('id')->middleware(['permission:inventory.manage_locations', 'throttle:20,1']);
            Route::post('/catalogue/locations/{id}/deactivate', [StockCatalogueController::class, 'deactivateLocation'])
                ->whereNumber('id')->middleware(['permission:inventory.manage_locations', 'throttle:20,1']);

            Route::get('/items', [StockItemController::class, 'index'])->middleware('permission:inventory.view');
            Route::post('/items', [StockItemController::class, 'store'])
                ->middleware(['permission:inventory.manage_items', 'throttle:30,1']);
            Route::get('/items/{id}', [StockItemController::class, 'show'])
                ->whereNumber('id')->middleware('permission:inventory.view');
            Route::put('/items/{id}', [StockItemController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:inventory.manage_items', 'throttle:30,1']);
            Route::patch('/items/{id}/status', [StockItemController::class, 'toggleStatus'])
                ->whereNumber('id')->middleware(['permission:inventory.manage_items', 'throttle:30,1']);

            Route::get('/summary', [InventoryReportController::class, 'summary'])
                ->middleware('permission:inventory.view');
            Route::get('/movements', [StockMovementController::class, 'index'])
                ->middleware('permission:inventory.view_movements');
            Route::post('/movements/opening-balance', [StockMovementController::class, 'storeOpeningBalance'])
                ->middleware(['permission:inventory.record_opening_balances', 'throttle:30,1']);
            Route::post('/movements/issue', [StockMovementController::class, 'storeIssue'])
                ->middleware(['permission:inventory.issue_stock', 'throttle:60,1']);
            Route::post('/movements/adjustment', [StockMovementController::class, 'storeAdjustment'])
                ->middleware(['permission:inventory.adjust_stock', 'throttle:60,1']);
            Route::post('/movements/wastage', [StockMovementController::class, 'storeWastage'])
                ->middleware(['permission:inventory.record_wastage', 'throttle:60,1']);

            Route::get('/transfers', [StockTransferController::class, 'index'])
                ->middleware('permission:inventory.view_movements');
            Route::post('/transfers', [StockTransferController::class, 'store'])
                ->middleware(['permission:inventory.transfer_stock', 'throttle:60,1']);

            Route::get('/batches', [StockBatchController::class, 'index'])->middleware('permission:inventory.view');
            Route::get('/batches/{id}', [StockBatchController::class, 'show'])
                ->whereNumber('id')->middleware('permission:inventory.view');

            Route::get('/stock-counts', [StockCountController::class, 'index'])->middleware('permission:inventory.view');
            Route::post('/stock-counts', [StockCountController::class, 'store'])
                ->middleware(['permission:inventory.manage_stock_counts', 'throttle:20,1']);
            Route::get('/stock-counts/{id}', [StockCountController::class, 'show'])
                ->whereNumber('id')->middleware('permission:inventory.view');
            Route::post('/stock-counts/{id}/record', [StockCountController::class, 'record'])
                ->whereNumber('id')->middleware(['permission:inventory.manage_stock_counts', 'throttle:60,1']);
            Route::post('/stock-counts/{id}/submit', [StockCountController::class, 'submit'])
                ->whereNumber('id')->middleware(['permission:inventory.manage_stock_counts', 'throttle:20,1']);
            Route::post('/stock-counts/{id}/approve', [StockCountController::class, 'approve'])
                ->whereNumber('id')->middleware(['permission:inventory.approve_stock_counts', 'throttle:20,1']);
            Route::post('/stock-counts/{id}/reject', [StockCountController::class, 'reject'])
                ->whereNumber('id')->middleware(['permission:inventory.approve_stock_counts', 'throttle:20,1']);

            Route::get('/reports/stock-on-hand', [InventoryReportController::class, 'stockOnHand'])
                ->middleware('permission:inventory.view_reports');
            Route::get('/reports/low-stock', [InventoryReportController::class, 'lowStock'])
                ->middleware('permission:inventory.view_reports');
            Route::get('/reports/movements', [InventoryReportController::class, 'movements'])
                ->middleware('permission:inventory.view_reports');
            Route::get('/reports/batches', [InventoryReportController::class, 'batches'])
                ->middleware('permission:inventory.view_reports');
            Route::get('/reports/wastage', [InventoryReportController::class, 'wastage'])
                ->middleware('permission:inventory.view_reports');
            Route::get('/reports/stock-counts', [InventoryReportController::class, 'stockCounts'])
                ->middleware('permission:inventory.view_reports');
            Route::get('/reports/balance-check', [InventoryReportController::class, 'balanceCheck'])
                ->middleware('permission:inventory.view_reports');
            Route::post('/balances/{itemId}/{locationId}/rebuild', [InventoryReportController::class, 'rebuildBalance'])
                ->whereNumber('itemId')->whereNumber('locationId')
                ->middleware(['permission:inventory.manage_items', 'throttle:10,1']);
        });

        Route::prefix('admin/suppliers')->group(function () {
            Route::get('/', [SupplierController::class, 'index'])->middleware('permission:suppliers.view');
            Route::post('/', [SupplierController::class, 'store'])
                ->middleware(['permission:suppliers.manage', 'throttle:20,1']);
            Route::get('/{id}', [SupplierController::class, 'show'])
                ->whereNumber('id')->middleware('permission:suppliers.view');
            Route::put('/{id}', [SupplierController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:suppliers.manage', 'throttle:20,1']);
            Route::post('/{id}/deactivate', [SupplierController::class, 'deactivate'])
                ->whereNumber('id')->middleware(['permission:suppliers.manage', 'throttle:20,1']);
        });

        Route::prefix('admin/purchase-requisitions')->group(function () {
            Route::get('/', [PurchaseRequisitionController::class, 'index'])->middleware('permission:procurement.view');
            Route::post('/', [PurchaseRequisitionController::class, 'store'])
                ->middleware(['permission:procurement.create_requisitions', 'throttle:30,1']);
            Route::get('/{id}', [PurchaseRequisitionController::class, 'show'])
                ->whereNumber('id')->middleware('permission:procurement.view');
            Route::put('/{id}', [PurchaseRequisitionController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:procurement.create_requisitions', 'throttle:30,1']);
            Route::post('/{id}/submit', [PurchaseRequisitionController::class, 'submit'])
                ->whereNumber('id')->middleware(['permission:procurement.create_requisitions', 'throttle:20,1']);
            Route::post('/{id}/approve', [PurchaseRequisitionController::class, 'approve'])
                ->whereNumber('id')->middleware(['permission:procurement.approve_requisitions', 'throttle:20,1']);
            Route::post('/{id}/reject', [PurchaseRequisitionController::class, 'reject'])
                ->whereNumber('id')->middleware(['permission:procurement.approve_requisitions', 'throttle:20,1']);
            Route::post('/{id}/cancel', [PurchaseRequisitionController::class, 'cancel'])
                ->whereNumber('id')->middleware(['permission:procurement.create_requisitions', 'throttle:20,1']);
        });

        Route::prefix('admin/purchase-orders')->group(function () {
            Route::get('/', [PurchaseOrderController::class, 'index'])->middleware('permission:procurement.view');
            Route::post('/', [PurchaseOrderController::class, 'store'])
                ->middleware(['permission:procurement.manage_purchase_orders', 'throttle:30,1']);
            Route::get('/{id}', [PurchaseOrderController::class, 'show'])
                ->whereNumber('id')->middleware('permission:procurement.view');
            Route::put('/{id}', [PurchaseOrderController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:procurement.manage_purchase_orders', 'throttle:30,1']);
            Route::post('/{id}/submit', [PurchaseOrderController::class, 'submit'])
                ->whereNumber('id')->middleware(['permission:procurement.manage_purchase_orders', 'throttle:20,1']);
            Route::post('/{id}/approve', [PurchaseOrderController::class, 'approve'])
                ->whereNumber('id')->middleware(['permission:procurement.approve_purchase_orders', 'throttle:20,1']);
            Route::post('/{id}/cancel', [PurchaseOrderController::class, 'cancel'])
                ->whereNumber('id')->middleware(['permission:procurement.manage_purchase_orders', 'throttle:20,1']);
            Route::post('/{id}/replacement', [PurchaseOrderController::class, 'replacement'])
                ->whereNumber('id')->middleware(['permission:procurement.manage_purchase_orders', 'throttle:20,1']);
        });

        Route::prefix('admin/goods-receipts')->group(function () {
            Route::get('/', [GoodsReceiptController::class, 'index'])->middleware('permission:procurement.view');
            Route::post('/', [GoodsReceiptController::class, 'store'])
                ->middleware(['permission:procurement.receive_goods', 'throttle:30,1']);
        });

        Route::prefix('admin/supplier-invoices')->group(function () {
            Route::get('/', [SupplierInvoiceController::class, 'index'])->middleware('permission:procurement.view');
            Route::post('/', [SupplierInvoiceController::class, 'store'])
                ->middleware(['permission:procurement.manage_supplier_invoices', 'throttle:20,1']);
        });

        Route::prefix('admin/procurement/reports')->group(function () {
            Route::get('/requisitions', [ProcurementReportController::class, 'requisitions'])
                ->middleware('permission:procurement.view_reports');
            Route::get('/purchase-orders', [ProcurementReportController::class, 'purchaseOrders'])
                ->middleware('permission:procurement.view_reports');
            Route::get('/receipts', [ProcurementReportController::class, 'receipts'])
                ->middleware('permission:procurement.view_reports');
            Route::get('/invoices', [ProcurementReportController::class, 'invoices'])
                ->middleware('permission:procurement.view_reports');
            Route::get('/suppliers', [ProcurementReportController::class, 'suppliers'])
                ->middleware(['permission:procurement.view_reports', 'permission:suppliers.view_reports']);
            Route::get('/demand', [ProcurementReportController::class, 'demand'])
                ->middleware('permission:procurement.view_reports');
        });

        // Phase 22: recipes, ingredient requirements and production issues.
        // Cost visibility is its own permission, separate from reading a recipe.
        Route::prefix('admin/recipes')->group(function () {
            Route::get('/categories', [RecipeCategoryController::class, 'index'])->middleware('permission:recipes.view');
            Route::post('/categories', [RecipeCategoryController::class, 'store'])
                ->middleware(['permission:recipes.update', 'throttle:20,1']);
            Route::put('/categories/{id}', [RecipeCategoryController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:recipes.update', 'throttle:20,1']);

            Route::get('/catalogue', [RecipeController::class, 'catalogue'])->middleware('permission:recipes.view');
            Route::get('/', [RecipeController::class, 'index'])->middleware('permission:recipes.view');
            Route::post('/', [RecipeController::class, 'store'])
                ->middleware(['permission:recipes.create', 'throttle:30,1']);
            Route::get('/{id}', [RecipeController::class, 'show'])
                ->whereNumber('id')->middleware('permission:recipes.view');
            Route::put('/{id}', [RecipeController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:recipes.update', 'throttle:30,1']);
            Route::post('/{id}/archive', [RecipeController::class, 'archive'])
                ->whereNumber('id')->middleware(['permission:recipes.archive', 'throttle:20,1']);
            Route::post('/{id}/versions', [RecipeController::class, 'openVersion'])
                ->whereNumber('id')->middleware(['permission:recipes.update', 'throttle:20,1']);
            Route::get('/{id}/cost', [RecipeController::class, 'currentCost'])
                ->whereNumber('id')->middleware('permission:recipes.view_costs');
            Route::post('/{id}/cost/recalculate', [RecipeController::class, 'recalculateCost'])
                ->whereNumber('id')->middleware(['permission:recipes.calculate_costs', 'throttle:20,1']);
        });

        Route::prefix('admin/recipe-versions')->group(function () {
            Route::put('/{id}', [RecipeVersionController::class, 'update'])
                ->whereNumber('id')->middleware(['permission:recipes.manage_ingredients', 'throttle:60,1']);
            Route::post('/{id}/submit', [RecipeVersionController::class, 'submit'])
                ->whereNumber('id')->middleware(['permission:recipes.submit', 'throttle:20,1']);
            Route::post('/{id}/approve', [RecipeVersionController::class, 'approve'])
                ->whereNumber('id')->middleware(['permission:recipes.approve', 'throttle:20,1']);
            Route::post('/{id}/reject', [RecipeVersionController::class, 'reject'])
                ->whereNumber('id')->middleware(['permission:recipes.approve', 'throttle:20,1']);
            Route::get('/{id}/cost', [RecipeVersionController::class, 'cost'])
                ->whereNumber('id')->middleware('permission:recipes.view_costs');
        });

        Route::prefix('admin/ingredient-requirements')->group(function () {
            Route::get('/catalogue', [IngredientRequirementController::class, 'catalogue'])
                ->middleware('permission:ingredient_requirements.view');
            Route::get('/', [IngredientRequirementController::class, 'index'])
                ->middleware('permission:ingredient_requirements.view');
            Route::post('/calculate', [IngredientRequirementController::class, 'calculate'])
                ->middleware(['permission:ingredient_requirements.calculate', 'throttle:20,1']);
            Route::get('/{id}', [IngredientRequirementController::class, 'show'])
                ->whereNumber('id')->middleware('permission:ingredient_requirements.view');
        });

        Route::prefix('admin/production-ingredient-issues')->group(function () {
            Route::get('/catalogue', [ProductionIngredientIssueController::class, 'catalogue'])
                ->middleware('permission:production_ingredients.view');
            Route::get('/batches', [ProductionIngredientIssueController::class, 'batches'])
                ->middleware('permission:production_ingredients.view');
            Route::get('/', [ProductionIngredientIssueController::class, 'index'])
                ->middleware('permission:production_ingredients.view');
            Route::post('/', [ProductionIngredientIssueController::class, 'store'])
                ->middleware(['permission:production_ingredients.issue', 'throttle:60,1']);
        });
    });
});
