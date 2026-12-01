# Phase 26 — Dependency Register

Each entry names what Phase 26 depends on, the evidence in the repository, and
what remains blocked while a dependency is not satisfied.

---

## 1. Satisfied dependencies (verified in source)

| ID | Dependency | Evidence | Status |
| --- | --- | --- | --- |
| DEP-01 | Phase 25 merged | PR #42, `ea51f07` | SATISFIED |
| DEP-02 | Customer identity and organisations | `organisations`, `organisation_memberships`, `OrganisationAuthorization` | SATISFIED |
| DEP-03 | Organisation-scoped permission middleware | `EnsureOrganisationPermission`, `EnsureCustomerFullyVerified` | SATISFIED |
| DEP-04 | Corporate intake precedent for order creation | `CorporateMealOrderService::createOrder()` | SATISFIED |
| DEP-05 | School delivery locations | `school_delivery_locations`, `SchoolDeliveryLocation` | SATISFIED |
| DEP-06 | Ordinary order engine | `Order`, `OrderItem`, `OrderStatusHistory`, `OrderService::generateOrderNumber()` | SATISFIED |
| DEP-07 | Production hand-off | `ProductionJobService::attemptSyncFromOrder()` | SATISFIED |
| DEP-08 | Commercial documents and canonical balances | `CommercialDocument`, `PaymentAllocationService::invoiceOutstandingMinor()` | SATISFIED |
| DEP-09 | Audit trail | `AuditService::log()` → `admin_audit_logs` | SATISFIED |
| DEP-10 | RBAC permissions and seeding | `Permission`, `Role`, `RoleAndPermissionSeeder` | SATISFIED |
| DEP-11 | Menu items with availability | `MenuItem.is_available`, `menu_items` | SATISFIED |
| DEP-12 | Delivery zones for delivery occurrences | `DeliveryZone`, `service_contract_locations.delivery_zone_id` | SATISFIED |
| DEP-13 | Financial permission for contract balances | `financials.receivables.view` | SATISFIED |
| DEP-14 | Isolated test database guard | `Tests\TestCase` protected-database list | SATISFIED |
| DEP-15 | MySQL 8.4 service | compose `mysql:8.4` | SATISFIED |
| DEP-16 | Design system and shared UI kit | `InventoryUi`, `FinanceUi`, theme tokens | SATISFIED |

---

## 2. Unsatisfied dependencies (blocking features)

| ID | Missing dependency | Blocks | Resolution |
| --- | --- | --- | --- |
| BLK-01 | Attendance / adjustment billing rule (D26-08) | Automatic credits, refunds and discounts for absences and closures | Owner decision |
| BLK-02 | Invoice-issuance policy for recurring services (D26-09) | Automatic recurring invoicing, advance/arrears pro-rating | Owner decision |
| BLK-03 | Credit-terms eligibility (D26-10) | Contract-granted credit, deposits, non-payment suspension | Owner decision + Phase 25 policy |
| BLK-04 | Approval thresholds (D26-02) | Value-banded contract approval matrix | Owner decision |
| BLK-05 | Holiday calendar (D26-05) | Automatic holiday exclusion | Owner-supplied calendar |
| BLK-06 | Document storage and signature policy (D26-18) | Uploaded signed contracts, customer e-acceptance | Owner decision + storage policy |
| BLK-07 | SLA targets (D26-13) | Measured service-level compliance | Owner-supplied targets |
| BLK-08 | Scheduled generation (D26-14) | A cron/scheduler calling the generation endpoint | Owner confirmation of the window; the endpoint is ready |
| BLK-09 | Customer notification of price changes (D26-15) | Notification on amendment approval | Owner decision on notification policy |
| BLK-10 | Performance/utilisation reporting (D26-19) | Contract utilisation and SLA reports | Depends on BLK-01, BLK-07 |

---

## 3. Cross-phase integration map

| Phase | Integration point | Phase 26 behaviour |
| --- | --- | --- |
| 13 Corporate meals | Order creation pattern | Same ordinary order record, organisation ownership preserved |
| 14 School meals | School organisations, delivery locations, dietary | School contracts require a school organisation; locations may link a school delivery point |
| 16 Commercial documents | Invoice history and outstanding balance | Read-only; calculated by `PaymentAllocationService` |
| 17 Production | `attemptSyncFromOrder()` | Generated orders create/link a production job |
| 18 Notifications | Event recording | Contract, plan and occurrence events recorded; no new channel |
| 19 Reporting | Registers and figures | Contract and occurrence fields available to the existing registers |
| 21 Inventory | Ingredient requirements | Occurrence orders flow through the existing requirement engine |
| 22 Recipes | Requirement runs | Unchanged; driven by the generated order |
| 23 Kitchen (KDS) | Production jobs | Occurrence orders appear in the existing kitchen queue |
| 24 Delivery | Dispatch and delivery zones | Delivery occurrences use the contract location's zone |
| 25 Financial management | Credit limits, receivables, allocations | Read-only contract balance; no new ledger |

---

## 4. Runtime prerequisites

| Prerequisite | Where it is satisfied |
| --- | --- |
| Migrations applied | `2026_12_09_000001`, `2026_12_09_000002` |
| Permissions seeded | Phase 26 permission migration + `RoleAndPermissionSeeder` |
| `contracts.view` granted to order-operations roles | Phase 26 permission migration |
| Mutation permissions granted | `super-admin` only; owner assigns others (D26-02) |
| Organisation representative permissions | `OrganisationAuthorization` corporate and school maps |
