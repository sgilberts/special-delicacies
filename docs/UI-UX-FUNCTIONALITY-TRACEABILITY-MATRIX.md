# UI/UX Functionality Traceability Matrix

Every row traces one documented requirement (see
`docs/UI-UX-FUNCTIONALITY-REQUIREMENTS-INVENTORY.md`) to the backend that implements it, the
frontend surface that exposes it, the state found after the Google AI Studio redesign, the action
taken, and how it was verified.

**Status vocabulary**

- **COMPLIANT** — documentation, backend and frontend agree; nothing changed.
- **UI MISMATCH** — backend capability exists but the redesigned frontend did not expose or
  correctly invoke it (all such rows were corrected in this reconciliation).
- **IMPLEMENTATION MISMATCH** — frontend and backend disagree with the documentation; needs
  separate investigation/authorisation.
- **NOT VERIFIED** — insufficient evidence in this environment.
- **DOCUMENTED LIMITATION** — the approved specification itself defers the capability.

Backend contract reference: `backend/routes/api.php` and
`php artisan route:list --path=api` (read-only, executed in the sandbox).

---

## A. Public storefront and ordering

| Module | Documented requirement | Backend implementation | Frontend implementation | Status before | Required action | Verification |
|---|---|---|---|---|---|---|
| Homepage content | Saved content drives the home page (`GET /api/v1/content`) | `ContentController@index` → `api/v1/content` | `useRestaurantContent()` hook | **UI MISMATCH** — hook called `/public/content` (404), so the page silently fell back to hardcoded copy | Point hook at `/content`, re-apply saved favicon | `curl /api/v1/content` → 200; `/public/content` → 404; home page renders saved content |
| Menu browsing | DB categories/items with GH₵ prices | `MenuController@index` | `MenuPage` via `api.get('/menu')` | COMPLIANT | none | Page loads categories/items (browser) |
| Branding | Logo + favicon applied from settings | `AdminWebsiteContentController` | `useRestaurantContent` + `applyFavicon` | **UI MISMATCH** — `applyFavicon` deleted from `assetUrl.ts` | Restore `applyFavicon` and call it after content load | Typecheck/build pass; code path exercised on content load |
| Gallery | Published gallery items render | `ContentController@index` | `GalleryPage` | COMPLIANT | none | Page renders |
| Contact | Message stored | `ContactController@store` | `ContactPage` posts `/contact` | COMPLIANT | none | Endpoint exists; form wired |
| Table QR resolution | `/table/?token=<64>` resolves the table | `TableQrController@resolve` → `api/v1/table-lookup/{token}` | `QrLandingPage` | **UI MISMATCH** — read token only from the path segment, then fell back to a demo token `tbl-t1-demo` and faked "Table T1 / Main Dining Hall" | Read `?token=` as well, remove demo fallback, show a real error | Invalid token → "This table QR code is invalid or has been revoked…" (browser); no fake table |
| QR order creation | `POST /orders` with `qr_token`, `items[]`, `payment_method` in `cash,gateway` | `OrderController@store` + `CreateOrderRequest` | `QrLandingPage.placeDineInOrder` | **UI MISMATCH** — posted `table_number` and `payment_method: "pay_at_table"`; no `qr_token`; backend would answer 422 for every order | Send `qr_token`, `order_type: dine_in`, valid payment method, redirect to checkout when returned | Typecheck; request shape matches `CreateOrderRequest` rules |
| QR online payment | Optional gateway redirect | `PaymentController` + `payment-options` | `QrLandingPage` | **UI MISMATCH** — no payment choice | Cash/gateway choice shown when online payment is enabled; email required for gateway | Endpoint `GET /api/v1/payment-options` present |
| Delivery checkout | Zone fee, address, online food payment, fee method | `CreateOrderRequest`, `OrderService` | `DeliveryCheckoutPage` | **UI MISMATCH** — posted `payment_method: "pay_on_delivery"` (invalid) and `notes` (ignored); no `delivery_fee_payment_method`/`include_delivery_fee`; no gateway redirect → every delivery order 422 | Correct payload, require email, add fee-method choice, redirect to `payment_checkout_url` | Payload now matches the Form Request; build/typecheck |
| Delivery confirmation | Order number shown, link to tracking | `orders/track/{orderNumber}` | `DeliveryConfirmationPage` | COMPLIANT (reduced: order summary removed) | none — recorded as a cosmetic reduction | Page renders, links resolve |
| Payment result | Server-verified status; truthful failure states | `PaymentController@verify` → `payments/verify/{reference}` | `PaymentResultPage` | **UI MISMATCH** — invented reference `SD-PAY-DEMO` and set status to "succeeded" whenever verification failed | Rebuilt on the redesigned card: verify, honest paid/pending/cancelled/unknown states, order tracking, retry | Typecheck/build; states driven by API result |
| Order tracking | Status timeline by order number | `OrderController@track` | `OrderTrackingPage` | COMPLIANT | none | Endpoint exists; page calls it |

## B. Customer identity and portal

| Module | Documented requirement | Backend implementation | Frontend implementation | Status before | Required action | Verification |
|---|---|---|---|---|---|---|
| Staff login | Sanctum login, role-gated console | `AuthController@login` | `AdminLoginPage` | **UI MISMATCH** — advertised a "Quick Fill Demo Role (password: password)" panel with hardcoded demo credentials | Removed the demo panel; kept the designed form | Browser: seeded super-admin signs in and lands on the dashboard |
| Password recovery | Email/phone OTP reset | `PasswordRecoveryController` | `PasswordRecoveryPage` | **UI MISMATCH** — reduced to a 68-line static form with no API call | Restored the wired page | Typecheck/build |
| Customer registration / verification | Register, verify email + phone | `AuthController`, `AccountVerificationController` | `CustomerRegisterPage`, `CustomerLoginPage` | COMPLIANT | none | Endpoints exist |
| Customer account & addresses | Profile, addresses | `CustomerController`, `CustomerAddressController` | `CustomerAccountPage`, `CustomerAddressesPage` | COMPLIANT | none | Endpoints exist |
| Customer payments | Payment history | `CustomerPaymentController` | `CustomerPaymentsPage` | **UI MISMATCH** — replaced by a generic 12-line module stub | Restored the wired page | Typecheck/build |
| Customer documents | Quotations/invoices, detail | `CustomerCommercialDocumentController` | `CustomerDocumentsPage`, `CustomerDocumentDetailPage` | **UI MISMATCH** — generic stubs | Restored | Typecheck/build |
| Organisations | Membership, detail, contracts | `OrganisationController`, `OrganisationContractController` | `OrganisationDetailPage`, `OrganisationContractsPage` | **UI MISMATCH** — generic stubs | Restored | Typecheck/build |
| School accounts | Students, dietary, weekly menus, orders | `SchoolController`, `SchoolStudentController`, `SchoolMealController` | 7 `School*Page` files | **UI MISMATCH** — generic stubs (`CustomerPortalModulePage`) that listed an endpoint instead of the real forms | Restored all seven pages | Typecheck/build |
| Corporate meals | Dashboard, weekly menu, orders, new order, detail | `CorporateMealController` | 5 `Corporate*Page` files | **UI MISMATCH** — generic stubs | Restored | Typecheck/build |
| Reservations (customer) | List, detail, cancel | `CustomerReservationController` | `CustomerReservationsPage`, `CustomerReservationDetailPage` | COMPLIANT | none | Endpoints exist |
| Notifications | Notification centre, read state | `CustomerNotificationController` | `NotificationCentrePage` | COMPLIANT (reduced) | none — recorded | Endpoint exists |

## C. Staff and operational portals

| Module | Documented requirement | Backend implementation | Frontend implementation | Status before | Status after |
|---|---|---|---|---|---|
| Staff dashboard | Live operational snapshot | `AdminDashboardController@stats` | `AdminDashboardPage` | COMPLIANT | COMPLIANT — verified in browser (live figures rendered) |
| Waiter dashboard | Confirm/complete dine-in & takeaway | `OrderController@updateStatus` | `WaiterDashboard` | **UI MISMATCH** — replaced by a generic order queue with mock data | COMPLIANT — restored (typecheck/build; route renders) |
| Kitchen dashboard | Advance preparing/ready | `KitchenController` | `KitchenDashboard` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Kitchen display | Live pass, 20 API interactions | `KitchenController` | `AdminKitchenDisplayPage` | **UI MISMATCH** — 11-line wrapper over a mock queue | COMPLIANT — restored; route renders in browser |
| Delivery dashboard | Dispatch overview | `DeliveryDispatchController` | `DeliveryDashboard` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Driver workspace | Accept/collect/deliver | `DriverWorkspaceController` | `DriverWorkspacePage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Order oversight | Filter, search, page, status actions | `AdminOrderController` | `AdminOrdersPage` | Reduced but API-backed | COMPLIANT (reduced) — recorded |
| Staff directory & RBAC | Staff CRUD, roles, permissions | `AdminStaffController`, `AdminRolePermissionController` | `AdminStaffPage`, `AdminRolesPage` | **UI MISMATCH** — staff page read-only (61 lines vs 1,134); roles page mock | COMPLIANT — restored both |
| Tables & QR management | Create tables, generate/revoke/delete QR | `RestaurantTableController`, `AdminTableQrController` | `AdminTablesPage`, `AdminQrCodesPage` | **UI MISMATCH** — QR page read-only grid (58 lines vs 770) | COMPLIANT — QR page restored; tables page API-backed (reduced) recorded |
| Menu management | Categories, items, prices, images | `MenuCategoryController`, `MenuItemController`, `MenuPriceController` | `AdminCategoriesPage`, `AdminMenuItemsPage`, `AdminMenuOverviewPage` | Reduced but API-backed | COMPLIANT (reduced) — recorded |
| Settings & content | Restaurant settings, content, gallery, logo/favicon | `RestaurantSettingController`, `AdminWebsiteContentController` | `AdminSettingsPage`, `AdminContentPage` | **UI MISMATCH** — settings reduced to 6 fields; content reduced to hero text (453 → 76 lines) | COMPLIANT — both restored |
| Audit logs | Filter/page audit entries | `AdminAuditLogController` | `AdminAuditLogsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Reverb monitor | Connect, ping, live stream | `ReverbController` | `AdminReverbPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Chat | Inbox, thread, receipts, settings | `ChatAdminController` | `AdminChatPage`, `AdminChatSettingsPage` | Settings page mock | COMPLIANT — settings restored; inbox API-backed |

## D. Operations modules (inventory → intelligence)

| Module | Documented requirement | Backend implementation | Frontend implementation | Status before | Status after |
|---|---|---|---|---|---|
| Inventory catalogue | Items, categories, units, locations | `StockCatalogueController`, `StockItemController` | `AdminStockItemsPage` | **UI MISMATCH** — 3 hardcoded demo SKUs | COMPLIANT — restored; verified in browser (filters, tabs, empty state, no demo SKUs) |
| Stock operations | Movements, transfers, batches | `StockMovementController`, `StockTransferController`, `StockBatchController` | `AdminStockOperationsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Stock counts | Count sheets, approve/reject | `StockCountController` | `AdminStockCountsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Inventory overview & reports | Balances, on-hand, reports | `InventoryReportController` | `AdminInventoryPage`, `AdminInventoryReportsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Suppliers | CRUD, invoices | `SupplierController`, `SupplierInvoiceController` | `AdminSuppliersPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Requisitions | Draft→approve | `PurchaseRequisitionController` | `AdminPurchaseRequisitionsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Purchase orders | Submit→approve→receive | `PurchaseOrderController`, `GoodsReceiptController` | `AdminPurchaseOrdersPage` | **UI MISMATCH** — 1 demo PO | COMPLIANT — restored; verified in browser (no demo PO) |
| Procurement reports | Spend/lead-time reporting | `ProcurementReportController` | `AdminProcurementReportsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Packaging & labels | Production packaging/labels | `ProductionController` | `AdminPackagingPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Recipes & detail | Versioned recipes | `RecipeController`, `RecipeVersionController`, `RecipeCategoryController` | `AdminRecipesPage`, `AdminRecipeDetailPage` | **UI MISMATCH** — mock with invented ingredients | COMPLIANT — restored |
| Ingredient requirements | Compute from orders | `IngredientRequirementController` | `AdminIngredientRequirementsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Production issues | Issue ingredients to production | `ProductionIngredientIssueController` | `AdminProductionIssuesPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Production queue | Jobs and statuses | `ProductionController` | `AdminProductionPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Dispatch centre | Assign and advance deliveries | `DeliveryDispatchController` | `AdminDispatchPage`, `AdminDispatchCentrePage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Fleet | Riders/vehicles | `DeliveryFleetController` | `AdminFleetPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Delivery report | Delivery metrics | `ReportingController` | `AdminDeliveryOperationsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Reservations admin | Categories, areas, reservations | `Admin\ReservationController`, `SeatingAreaController`, `ReservationCategoryController` | `AdminReservationsPage`, `AdminSeatingAreasPage` | Reduced but API-backed | COMPLIANT (reduced) — recorded |
| Catering admin | Requests, clarify, cancel, production | `Admin\CateringController` | `AdminCateringPage`, `AdminCateringProductionPage` | Production page mock; requests page reduced | COMPLIANT — production restored |
| Weekly menus | Publish/unpublish, options | `WeeklyMenuController` | `AdminWeeklyMenusPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Corporate & school orders (admin) | Review, produce | `CorporateOrderController`, `SchoolOrderController` | `AdminCorporateOrdersPage`, `AdminSchoolOrdersPage`, `AdminSchoolProductionPage`, `AdminSchoolsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Contracts & recurring | Contract lifecycle, occurrences | `ServiceContractController`, `RecurringPlanController`, `RecurringOccurrenceController` | `AdminContractsPage`, `AdminRecurringMealsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Commercial documents | Quotations/invoices | `CommercialDocumentController` | `AdminCommercialDocumentsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Payments & allocation | Allocate receipts | `PaymentAllocationController` | `AdminPaymentAllocationsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Deposits & credit | Staff deposit, credit ledger | `DepositController`, `CustomerCreditController` | `StaffDepositPanel`, `AdminCustomerCreditPage` | Credit page mock | COMPLIANT — restored |
| Refunds, credit notes, reversals | Stage 4C workflows | `RefundController`, `CreditNoteController`, `CreditReversalController` | `AdminRefundsPage`, `AdminCreditNotesPage`, `AdminCreditReversalsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Financial management | Categories, receivables, payables, cost centres, summary | `Finance\*Controller`, `FinancialController` | `AdminFinancialManagementPage`, `AdminFinancialCategoriesPage`, `AdminReceivablesPage`, `AdminPayablesPage`, `AdminCostCentresPage`, `AdminOperationalSummaryPage` | **UI MISMATCH** — hardcoded financial totals (e.g. "GH₵ 45,200.00") | COMPLIANT — restored; verified in browser (fake totals gone) |
| Credit limits | Independent approval | `Finance\CustomerCreditLimitController` | `AdminCreditLimitsPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Financial dashboard | Snapshot, gateways, deposits, ledger | `FinancialController@snapshot` | `AdminFinancialsPage` | Reduced but API-backed | COMPLIANT (reduced: transaction ledger not shown) — recorded |
| CRM | Segments, activity, consent | `CrmCustomerController` | `AdminCrmPage` | Reduced but API-backed | COMPLIANT (reduced) — recorded |
| Loyalty | Accounts, ledger, rewards | `AdminLoyaltyController`, `AdminLoyaltyRewardController` | `AdminLoyaltyPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Marketing & vouchers | Campaigns, vouchers, consent | `MarketingController`, `VoucherController` | `AdminMarketingPage`, `AdminVouchersPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Feedback | Customer feedback review | `AdminCustomerFeedbackController` | `AdminFeedbackPage` | **UI MISMATCH** — mock | COMPLIANT — restored |
| Intelligence | Forecasts, planning, anomalies, assistant | `Intelligence\*Controller` | 8 `Admin*Forecast/MenuPlanning/PurchasingSuggestions/Anomalies/Intelligence*` pages | **UI MISMATCH** — mock | COMPLIANT — restored |
| Real-time | Reverb/Echo broadcasts | `events/*`, `/broadcasting/auth` | `lib/echo.ts`, `useOrdersRealTime`, `useKitchenRealTime` | **UI MISMATCH** — Echo replaced by a no-op client; every subscription silently dead | COMPLIANT — real `laravel-echo` client restored |
| Permissions | Server-mirrored capability checks | policies + `permission:` middleware | `lib/permissionAccess.ts` | **UI MISMATCH** — `hasAnyPermission(perms, [])` returned `true` (widened rendering) | COMPLIANT — stricter prior semantics restored |

## E. Known non-UI findings (not changed)

| Finding | Backend behaviour | Frontend impact | Classification |
|---|---|---|---|
| `docs/ARCHITECTURE.md` status table lists Phases 5–11 as "Planned" | Phases 5–27 are implemented (route list) | None — documentation staleness only | DOCUMENTED LIMITATION (historical doc) |
| Delivery food order requires online payment (`payment_method=gateway`) | Enforced in `CreateOrderRequest@withValidator` | A restaurant with no enabled gateway cannot take delivery orders | DOCUMENTED LIMITATION — configuration, not code |
| `AdminWorkspaceModule` generic component remains in the tree | n/a | Unused after restoration | Housekeeping only |
| `public/DeliveryConfirmationPage` no longer shows the itemised summary | Data still available via `orders/track/{orderNumber}` | Cosmetic reduction | NOT CHANGED — recorded |

## F. Items not automatically verified in this environment

| Item | Why | What would verify it |
|---|---|---|
| Live order placement (QR, delivery, pickup) | Writing an order mutates `special_delicacies_db`, which this task forbids | Manual browser order in a non-protected environment |
| Provider checkout / webhook / refunds | Needs live Paystack/Hubtel/Kora test credentials | Provider sandbox run |
| Real-time event delivery | Needs two concurrent participants (staff screen + order action) | Two-browser session |
| Signed-in customer portal screens | No customer session available; creating one writes to the protected DB | Customer login by the owner |
| Full responsive sweep of every restored page | Time-boxed; inventory module swept at 1280/768/375 | Manual pass per breakpoint |
