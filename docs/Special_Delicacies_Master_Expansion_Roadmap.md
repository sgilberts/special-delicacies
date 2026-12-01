# SPECIAL DELICACIES

## Master Expansion Roadmap and Phase-Sequencing Document

**Document purpose:** Consolidated working roadmap for the complete
Special Delicacies platform\
**Platform vision:** Integrated Restaurant Operations, Catering,
Hospitality and Food-Service Management Platform\
**Current accepted expansion baseline:** Phase 11B.6 --- Commercial
Documents, Financial Architecture and Integration Decisions (Workstreams
C and D, Gate G3)\
**Customer access model:** Hybrid --- public request/guest access plus
authenticated customer and organisation portals\
**Catering payment model:** Custom deposit amount per approved
quotation/order\
**Reservation payment model:** Percentage deposit configurable per
reservation, with configurable defaults\
**Status:** Master sequencing baseline prepared from the owner's
supplied scope and decisions. Each phase still requires its own
implementation authorization and acceptance.

------------------------------------------------------------------------

# 1. Purpose and governing principles

This document consolidates the approved direction, existing project
context, agreed business decisions, proposed capabilities and the
expanded phase sequence into one roadmap.

It is intended to be the authoritative planning reference for sequencing
future Special Delicacies work. It does not itself authorize
implementation of every listed phase. Work proceeds one phase at a time,
with a specific execution instruction, review of evidence and owner
acceptance before moving forward.

The platform is an extension of the existing Special Delicacies
application. It is not a replacement application and must not become a
collection of disconnected systems.

## 1.1 Core architectural principles

1.  **Preserve the existing application.** Extend working restaurant
    operations rather than rebuilding them.
2.  **One shared order foundation.** Ordinary orders, catering,
    corporate meals, school meals and reservation-related food orders
    should reuse shared order capabilities where their workflows
    overlap.
3.  **One financial foundation.** Quotations, invoices, deposits,
    payments, allocations, customer credit, refunds and reconciliation
    must use the established financial architecture rather than creating
    separate financial systems.
4.  **One organisation and identity foundation.** Customer identities,
    organisation accounts, memberships and permissions must remain
    consistent across business areas.
5.  **One production and fulfilment foundation.** Different order
    categories may have distinct workflows but should share production,
    dispatch and delivery capabilities where appropriate.
6.  **One inventory and recipe foundation.** Ingredient stock, recipes,
    costing and purchasing should connect to production and confirmed
    demand.
7.  **One reservation availability engine.** Table, multi-table and
    whole-venue bookings must use a common concurrency-safe availability
    model.
8.  **One dietary and food-safety model.** Dietary preferences,
    allergies, ingredient exclusions and special preparation
    instructions must be structured and reusable across schools,
    corporate meals and catering.
9.  **One universal design system.** Public, customer, organisation,
    staff and administrative interfaces share the same design tokens,
    components and theme behaviour.
10. **Auditable business operations.** Financial, permission, menu,
    order, reservation, production and delivery changes must retain
    appropriate history.
11. **No invented business rules.** Prices, deposit policies,
    cancellation terms, preparation times, capacity limits and service
    commitments must be established by the restaurant.
12. **Incremental delivery.** Each phase has defined dependencies,
    deliverables, acceptance criteria and a stop point.

## 1.2 Scope discipline

-   Existing Phases 1--10 remain part of the same application and are to
    be preserved.
-   The original finalisation work is postponed until the expanded
    functionality is complete.
-   The expanded roadmap is sequenced through Phase 29.
-   No phase is considered implemented or accepted merely because it
    appears in this roadmap.
-   Later phases must not be started early unless the owner explicitly
    authorizes a dependency task.
-   Any material change to the agreed architecture, scope or business
    rules must be presented for owner approval before implementation.

------------------------------------------------------------------------

# 2. Confirmed platform decisions

## 2.1 Customer access: Hybrid

The platform will support both public and authenticated interactions.

### Public access

A person may submit an initial request without being forced to register.
Public workflows may include:

-   Event catering enquiries and requests.
-   Bulk food-order requests.
-   Event date, venue, guest-count and delivery details.
-   Meal and quantity selections.
-   Quotation requests.
-   Receipt of quotations and invoices through configured communication
    channels.
-   Tracking through a unique reference and suitable verification.

A public customer may later register or sign in to maintain an account
and view eligible history.

Public access must not expose private customer, organisation, financial
or operational information.

### Authenticated customer access

Authenticated customers may access their own eligible profile,
addresses, orders, quotations, invoices, payments, reservations and
history, subject to verification and authorization rules.

### Authenticated organisation portals

Companies and schools will have organisation accounts with multiple
authorised representatives. The platform must support
organisation-specific access, membership status and permission checks.

Proposed organisation roles include:

-   Organisation administrator.
-   Meal coordinator.
-   Finance officer.
-   Other authorised representatives.

The exact permission assignments must be defined through the existing
RBAC architecture and approved organisational policies. Role names must
not be treated as a substitute for backend permission enforcement.

## 2.2 Catering payment: Custom deposit

Catering and other approved quotation-based work will not be restricted
to one fixed deposit percentage.

For each approved quotation, authorised restaurant staff may configure:

-   A custom fixed deposit amount.
-   A percentage-based deposit when chosen by the restaurant.
-   Full payment where required.
-   Subsequent partial payments against the outstanding balance where
    authorised.
-   Payment deadlines.
-   Payment milestones where required.

The system calculates the remaining balance from the approved document
total and verified allocations.

The deposit must be non-negative and must not exceed the eligible
outstanding amount. Payment allocations must not exceed the amount due.
A quotation is not automatically a confirmed order: customer acceptance
and the restaurant's confirmation requirements must be satisfied.

## 2.3 Reservation payment: Configurable percentage per reservation

Reservation deposits are separate from the custom fixed-amount catering
deposit model.

The reservation model supports:

1.  An individually configured deposit percentage for each reservation.
2.  Configurable default percentages by reservation category, where the
    restaurant chooses to establish them.
3.  An authorised staff override for a particular reservation.
4.  Automatic calculation of the required deposit and remaining balance
    from the approved reservation quotation.
5.  Server-side verification of payment before confirmation.
6.  An audit trail recording who set or changed the percentage, when it
    changed and the resulting requirement.

The restaurant's actual default percentages, payment deadlines and
cancellation/refund rules must be supplied as business policies; this
roadmap does not invent them.

## 2.4 Technology and application architecture

Preserve the existing application architecture:

-   Laravel 13 backend.
-   React 19 and TypeScript frontend.
-   Vite and Tailwind CSS.
-   MySQL 8.4.
-   Laravel Sanctum authentication.
-   Laravel Reverb and Laravel Echo real-time infrastructure.
-   Existing REST API conventions.
-   Existing Paystack, Hubtel and Kora integrations.
-   Existing RBAC and permission engine.
-   Existing restaurant ordering, kitchen, delivery, chat, audit and
    financial capabilities.

Do not introduce a second application, authentication system, order
engine, payment engine or database platform where the existing
architecture can be extended.

------------------------------------------------------------------------

# 3. Existing platform baseline

The existing application has substantial restaurant functionality that
should be reused and protected. The supplied project assessment
identifies the following as existing capabilities or foundations:

-   Public restaurant website and menu management.
-   Ordinary dine-in and delivery ordering.
-   Restaurant tables and QR ordering.
-   Kitchen and waiter operations.
-   Delivery zones and dispatch capabilities.
-   Customer and staff authentication.
-   Database-driven role-based access control.
-   Paystack, Hubtel and Kora payment integrations.
-   Payment transaction records and financial reporting.
-   Chat, notifications and Reverb real-time communication.
-   Audit logging.
-   Customer identity and organisation foundations.
-   Commercial document foundations.
-   Payment allocations and customer credit foundations.

The roadmap assumes these capabilities remain part of the same
application. Each future phase must inspect the relevant existing
implementation before extending it and must not duplicate a working
capability unnecessarily.

## 3.1 Accepted expansion milestones

  -----------------------------------------------------------------------
  Milestone               Scope                   Current status
  ----------------------- ----------------------- -----------------------
  Phase 11A               Architecture and        Assessment work
                          expansion readiness     completed/reconciled in
                          assessment              the supplied project
                                                  history; retain its
                                                  findings as the
                                                  planning baseline

  Phase 11B.5             Customer identity and   **Accepted**
                          organisation            
                          foundation, Workstreams 
                          A and B                 

  Phase 11B.6             Commercial documents    **Accepted by the
                          and financial           owner**
                          architecture,           
                          Workstreams C and D,    
                          Gate G3; includes       
                          DEC-03 and DEC-08       
  -----------------------------------------------------------------------

### Phase 11B.6 accepted deliverables

The supplied completion report records the following implementation:

-   Organisation-to-order linking with server-side membership and
    permission resolution.
-   Organisation order history with `orders.view`.
-   Arkesel SMS OTP delivery adapter, disabled until credentials are
    configured.
-   Accepted quotation-to-draft-invoice promotion.
-   Payment schedules supporting deposit, instalment and balance
    planning.
-   Settlement summaries derived from actual payment allocations and
    applied customer credit.
-   Additive migrations for organisation/document order links and
    payment schedules.
-   Backend, frontend and running-application checks as described in the
    Phase 11B.6 report.

The report also records that SMS delivery was not live-tested because
credentials were not configured. The Arkesel integration should
therefore be treated as implemented but awaiting environment
configuration and controlled delivery verification.

The Phase 11B.6 report contains a database-isolation statement that
should be interpreted cautiously: it names a sandbox database with the
same name as the protected application database. Before any future
database operation, the environment must be positively identified as
isolated. This roadmap does not assert that the database-isolation
question has been independently resolved.

## 3.2 Phase 11 protection and recovery prerequisite

The Phase 11A assessment identified gaps in verified source and data
protection, including no verified backup and restore procedure in the
inspected environment at that time.

Before further substantial schema or financial changes, establish and
document a recoverable project baseline:

-   Review the complete project contents and protect secrets.
-   Establish an approved source backup and change-review process.
-   Create a consistent encrypted backup of the approved application
    database.
-   Back up uploaded media and required deployment configuration.
-   Securely preserve the Laravel application key and other
    recovery-critical secrets.
-   Document restoration steps.
-   Test restoration in an isolated environment.
-   Record the exact scope and result of the recovery test.

This is a programme-wide safety gate, not a claim that the protection
work has already been completed. Never inspect or modify `erm_db`. The
protected application database `special_delicacies_db` must not be used
for disposable tests, destructive test setup or unapproved migration
experiments.

------------------------------------------------------------------------

# 4. Master roadmap at a glance

The expanded roadmap contains the following phases:

  ------------------------------------------------------------------------
                         Phase Name                  Primary outcome
  ---------------------------- --------------------- ---------------------
                         1--10 Existing restaurant   Preserve and maintain
                               platform              the established
                                                     restaurant operations

                            11 Expanded architecture Shared identity,
                               and data foundation   organisation, order,
                                                     commercial-document
                                                     and financial
                                                     foundations

                            12 Event catering and    Public and
                               bulk orders           authenticated
                                                     catering requests,
                                                     review, quotation and
                                                     approval

                            13 Corporate accounts    Company meal
                               and weekly meals      programmes, weekly
                                                     menus and scheduled
                                                     deliveries

                            14 School accounts,      School meal
                               menus and dietary     programmes, student
                               management            dietary requirements
                                                     and special meal
                                                     production

                            15 Restaurant            Table, multi-table,
                               reservations and      private-area and
                               venue booking         whole-venue
                                                     reservations

                            16 Quotations, invoicing Unified commercial
                               and advanced payments documents, custom
                                                     deposits, reservation
                                                     deposits and payment
                                                     allocation

                            17 Production planning   Advance production,
                               and fulfilment        capacity, special
                                                     meals, dispatch and
                                                     delivery coordination

                            18 Tracking,             Secure tracking,
                               notifications and     reminders, histories
                               customer experience   and customer
                                                     communications

                            19 Reporting and         Operational,
                               management oversight  commercial, financial
                                                     and
                                                     service-performance
                                                     reporting

                            20 Customer CRM, loyalty Customer relationship
                               and marketing         management, loyalty
                                                     and promotional tools

                            21 Inventory,            Ingredient stock,
                               procurement and       purchasing,
                               supplier management   suppliers, batches
                                                     and stock control

                            22 Recipe management,    Recipe standards,
                               costing and           serving costs, menu
                               profitability         margins and
                                                     profitability

                            23 Kitchen Display       Live kitchen queues,
                               System and advanced   stations, batch
                               kitchen operations    production and
                                                     quality control

                            24 Delivery fleet and    Driver/vehicle
                               dispatch management   management, route
                                                     planning and delivery
                                                     proof

                            25 Advanced financial    Extended receivables,
                               management            payables, expenses,
                               enhancements          reconciliation and
                                                     management finance

                            26 Contracts,            Corporate/school
                               subscriptions and     contracts, recurring
                               recurring meal        schedules and service
                               services              agreements

                            27 AI-assisted           Human-supervised
                               forecasting and       forecasts, purchasing
                               business intelligence suggestions and
                                                     analytical assistance

                            28 Comprehensive         End-to-end, security,
                               integration and       regression,
                               quality assurance     performance and
                                                     operational
                                                     acceptance

                            29 Final documentation   User/technical
                               and deployment        documentation,
                               readiness             recovery validation
                                                     and production
                                                     readiness
  ------------------------------------------------------------------------

Phases 20--27 are the later capability expansion proposed in the
supplied planning discussion. Their inclusion establishes the intended
long-term sequence; their detailed business rules and implementation
scope must still be refined and authorised when each phase is reached.

------------------------------------------------------------------------

# 5. Detailed phase definitions

## Phase 1--10 --- Existing restaurant platform

**Status:** Existing application foundation; preserve.

These phases represent the previously developed restaurant platform.
This roadmap does not redefine or replace their historical scope.

Capabilities identified in the supplied project history include:

-   Public restaurant website and menu.
-   Customer ordering.
-   Dine-in, table and QR ordering.
-   Kitchen and waiter operations.
-   Delivery and dispatch.
-   Customer and staff authentication.
-   RBAC.
-   Payment gateway integrations.
-   Payment transaction records and financial reporting.
-   Chat, notifications and real-time infrastructure.
-   Audit logging.
-   Existing financial and operational foundations.

**Sequencing rule:** Do not rebuild these capabilities as part of later
phases. Extend them through documented integration points and run
relevant regression tests whenever shared services change.

## Phase 11 --- Expanded architecture and data foundation

**Status:** Foundation work has been delivered through accepted
sub-phases 11B.5 and 11B.6. The phase's historical assessment and
protection findings remain relevant.

**Purpose:** Establish the shared domain architecture required for
catering, institutional meals, reservations and the later hospitality
capabilities.

### Work areas

1.  Expanded business requirements and domain boundaries.
2.  Customer identity and organisation accounts.
3.  Organisation representatives, memberships and permissions.
4.  Shared advance-order relationships.
5.  Organisation-to-order linking.
6.  Commercial document foundations.
7.  Quotation-to-invoice promotion.
8.  Payment schedule planning and financial integration.
9.  SMS/OTP provider integration.
10. Project backup, recovery and safe development controls.

### Accepted sub-phase outcomes

-   **11B.5 --- Customer identity and organisation foundation:**
    accepted.
-   **11B.6 --- Commercial documents and financial architecture,
    Workstreams C and D, Gate G3:** accepted.

### Remaining governance requirements

-   Maintain the accepted Phase 11B.5 and 11B.6 implementation.
-   Complete any outstanding environment configuration required for
    Arkesel before claiming live SMS delivery.
-   Verify isolation before any database operation.
-   Establish a tested project and database recovery procedure before
    substantial further schema changes.
-   Do not silently reopen accepted work; any defect correction must be
    narrowly scoped and authorised.

**Exit criteria:** The shared foundations are available for reuse,
project recovery controls are documented and tested, and no unresolved
foundation defect blocks Phase 12.

## Phase 12 --- Event catering and bulk orders

**Purpose:** Allow individuals, families, organisations and event
customers to request and manage catering services and large food orders.

### Customer-facing capabilities

-   Public catering enquiry without mandatory registration.
-   Optional authenticated customer account.
-   Event type, date, time and expected guest count.
-   Event venue and delivery location.
-   Food and beverage selections.
-   Quantities and serving requirements.
-   Event setup and special service requests.
-   Supporting instructions and attachments where authorised.
-   Unique request/tracking reference.
-   Quotation review and customer approval.

### Restaurant capabilities

-   Review and qualify catering requests.
-   Confirm menu availability and production feasibility.
-   Configure pricing and approved service charges.
-   Prepare and revise quotations with historical snapshots.
-   Set a custom fixed deposit or other authorised payment terms per
    approved quotation.
-   Record acceptance and confirmation requirements.
-   Convert an approved request into the appropriate order/fulfilment
    records.
-   Manage event-specific notes and operational checklists.

### Event operations to support

-   Event planning checklist.
-   Equipment and serving-material requirements.
-   Catering staff allocation, when the staff module supports it.
-   Setup and breakdown schedules.
-   Food service timing.
-   Event-specific costing and performance information.
-   Post-event feedback.

### Dependencies

-   Phase 11 identity, organisation and commercial-document foundations.
-   Phase 16 payment and invoice capabilities as they become available.
-   Phase 17 production and fulfilment capabilities.

**Exit criteria:** A catering customer can submit a request, the
restaurant can review and quote it, the customer can approve the
quotation, and the resulting work is traceable through the existing
order and commercial-document foundations. Payment must follow the
authorised financial workflow.

## Phase 13 --- Corporate accounts and weekly meals

**Purpose:** Support companies and offices that order meals on a
recurring weekly or scheduled basis.

### Organisation capabilities

-   Corporate organisation profile.
-   Multiple authorised representatives.
-   Delivery locations.
-   Role-appropriate access for administrators, meal coordinators and
    finance officers.
-   Organisation order and document history.

### Weekly meal capabilities

-   Create weekly meal plans.
-   Propose menus to the restaurant.
-   Review restaurant-proposed menus.
-   Select meals for each day.
-   Set daily meal quantities.
-   Specify delivery locations and delivery times.
-   Submit menus for restaurant review and approval.
-   Amend quantities before configured cut-off times.
-   Review quotations, invoices, payments and balances.
-   Track individual scheduled deliveries.

### Contract and service preparation

The later Phase 26 contract module may formalise long-term service
agreements. Phase 13 should not create a parallel contract engine.

### Dependencies

-   Phase 11 organisation and order foundations.
-   Phase 16 commercial documents and payment capabilities.
-   Phase 17 production and delivery scheduling.
-   Phase 18 notifications and tracking.

**Exit criteria:** An authorised company representative can manage an
approved weekly meal programme, and each scheduled meal delivery can be
traced independently.

## Phase 14 --- School accounts, menus and dietary management

**Purpose:** Support schools ordering meals for students and staff,
including general dietary rules and individual special-meal
requirements.

### School portal

-   School registration and profile.
-   Multiple authorised representatives.
-   Meal coordinators and finance officers.
-   Delivery locations and schedules.
-   Weekly student meal plans.
-   Daily meal quantities.
-   School-proposed and restaurant-proposed menus.
-   Review, approval and amendment workflows.
-   Scheduled delivery histories.

### General dietary requirements

Allow school coordinators to define requirements applying to a menu,
meal or group, such as:

-   Ingredient exclusions.
-   Vegetarian menu requirements.
-   No-pork requirements.
-   Reduced-spice requirements.
-   Other restaurant-approved dietary instructions.

### Individual student requirements

Support school-managed student references or internal identifiers and
structured requirements, including:

-   Allergy.
-   Dietary preference.
-   Ingredient exclusion.
-   Required substitution.
-   Special preparation instruction.

Avoid exposing unnecessary student personal information to restaurant
staff.

### Special meal production

The production breakdown must calculate unique meal variants without
double-counting students who have overlapping requirements.

For example, one student who is both vegetarian and dairy-free is one
special meal with two restrictions, not two separate meals.

The system should support:

-   Standard meal quantities.
-   Special meal quantities.
-   Ingredient exclusions and substitutions.
-   Separate preparation instructions.
-   Special packaging and labelling.
-   Kitchen warnings.
-   Delivery and handover identification.

### Food-safety safeguards

-   Distinguish allergies from preferences.
-   Treat allergy instructions as safety-critical.
-   Map ingredients and allergens against recipes when the recipe
    foundation is available.
-   Provide warnings for known conflicts.
-   Require appropriate kitchen acknowledgement and verification.
-   Do not promise allergen-free preparation unless the restaurant has
    verified the necessary controls, including cross-contact procedures.

The dietary model should be reusable for corporate meals and event
catering, not restricted to schools.

**Dependencies:** Phases 11, 13, 16 and 17; Phase 22 provides deeper
recipe/ingredient allergen mapping.

**Exit criteria:** School meal schedules can represent standard and
special meals accurately, individual requirements are access-controlled,
production instructions are visible to authorised kitchen staff and meal
quantities reconcile without double-counting.

## Phase 15 --- Restaurant reservations and venue booking

**Purpose:** Provide a dedicated reservation and venue-management module
sharing the platform's identity, commercial-document and financial
foundations.

### Reservation types

1.  Single-table reservation.
2.  Multiple-table reservation.
3.  Private room or configured seating-area reservation, where
    available.
4.  Exclusive whole-restaurant reservation.
5.  Full-day or selected-time-period booking.
6.  Multi-day venue booking.

### Customer request details

-   Guest count.
-   Preferred date.
-   Start time and expected duration.
-   Selected table(s) or venue area.
-   Celebration or event type.
-   Seating preferences.
-   Special arrangements.
-   Food and beverage requirements.
-   Setup, decoration or additional service requests.
-   Contact and tracking details.

### Restaurant configuration

-   Tables and capacities.
-   Seating areas.
-   Indoor/outdoor/VIP/private-room groupings where applicable.
-   Table combinations and separation.
-   Whole-venue capacity.
-   Setup and cleanup buffers.
-   Reservation operating hours and cut-off rules.
-   Configurable hold duration and payment deadline.

### Availability and concurrency

-   Prevent overlapping reservations for the same table.
-   A whole-venue booking must conflict with all table and area
    reservations for the same period.
-   Multiple-table reservations must reserve all selected tables
    atomically.
-   Multi-day bookings must block every applicable period.
-   Availability checks must be enforced by backend/database transaction
    logic, not only by a calendar interface.
-   Use appropriate MySQL locking, constraints and transaction
    strategies to prevent concurrent double booking.
-   Expired unpaid holds must release availability safely.
-   Reservation status and payment status must remain separate.

### Review, quotation and deposit

1.  Customer checks availability and submits a request.
2.  Restaurant reviews the request and capacity.
3.  Restaurant approves, rejects or proposes changes.
4.  A quotation/invoice is prepared using shared commercial-document
    services.
5.  An authorised staff member sets the reservation deposit percentage
    for that reservation.
6.  Configurable category defaults may be offered for convenience.
7.  Customer pays the required deposit.
8.  Payment is verified server-side.
9.  Reservation is confirmed only when all configured confirmation
    requirements are met.

### Reservation management

-   Calendar dashboard.
-   Pending and confirmed bookings.
-   Table and venue availability.
-   Check-in and attendance.
-   Rescheduling requests.
-   Cancellation workflows.
-   Payment status and outstanding balances.
-   Reservation history and audit trail.
-   Confirmation and reminder notifications.

Cancellation, refund, no-show and rescheduling policies must be approved
by the restaurant and integrated with the existing financial
architecture. Do not invent those policies.

**Dependencies:** Phases 11 and 16; Phase 18 notifications; Phase 19
reporting.

**Exit criteria:** Table, multi-table and whole-venue availability is
concurrency-safe; verified deposits govern confirmation; booking and
payment statuses remain distinct; staff can manage reservations through
the calendar and seating configuration.

## Phase 16 --- Quotations, invoicing and advanced payments

**Purpose:** Extend the accepted commercial-document and payment
foundations into a complete shared commercial and payment workflow for
catering, corporate, school and reservation services.

### Commercial documents

-   Quotation creation and revision.
-   Customer and organisation ownership.
-   Document snapshots and history.
-   Customer review and acceptance.
-   Quotation-to-invoice promotion.
-   Invoice issue and due dates.
-   PDF generation.
-   Email delivery through configured infrastructure.
-   Receipts and payment history.
-   Outstanding balance presentation.

### Catering and general quotation deposits

-   Custom fixed deposit per approved quotation.
-   Percentage-based deposit when selected by authorised staff.
-   Full payment where required.
-   Partial payments against the outstanding balance where authorised.
-   Configurable payment deadlines and milestones.
-   Automatic balance calculations.

### Reservation deposits

-   Percentage-based deposit per reservation.
-   Configurable defaults by reservation type, if established by the
    restaurant.
-   Authorised per-reservation override.
-   Automatic deposit and outstanding balance calculation.

### Financial integrity

-   Use integer minor units for monetary calculations where required by
    the existing financial architecture.
-   Verify gateway payments server-side.
-   Preserve transaction references and audit history.
-   Prevent duplicate payment confirmation and allocation.
-   Prevent over-allocation.
-   Keep a payment transaction distinct from an invoice and from an
    allocation.
-   Do not treat a planned instalment as settled until real funds or
    eligible credit are applied.
-   Maintain currency consistency.
-   Preserve existing Paystack, Hubtel and Kora integrations.

### Dependencies

-   Phase 11 accepted financial and commercial foundations.
-   Phase 12--15 business workflows.
-   Existing Stage 4A payment allocations and Stage 4B customer credit.

**Exit criteria:** Each supported business workflow can issue
appropriate commercial documents and collect/allocate verified payments
without duplicating or corrupting financial records.

## Phase 17 --- Production planning and fulfilment

**Purpose:** Coordinate accepted orders and scheduled meal commitments
through kitchen preparation, quality control, packaging, dispatch and
delivery.

### Production capabilities

-   Advance production schedules.
-   Daily and weekly production views.
-   Bulk preparation quantities.
-   Production batches.
-   Preparation capacity and workload.
-   Preparation deadlines and priority.
-   Kitchen assignments.
-   Special meal quantities and instructions.
-   Ingredient and packaging requirements as inventory/recipe features
    become available.
-   Quality-control checks.
-   Production completion and exception records.

### Fulfilment capabilities

-   Dispatch scheduling.
-   Multiple delivery occurrences for recurring programmes.
-   Independent delivery quantities and statuses.
-   Delivery location and time.
-   Handover confirmation.
-   Partial delivery and exception handling where authorised.
-   Delivery history.

### Capacity and acceptance

-   Configurable minimum preparation notice.
-   Configurable order cut-off and amendment deadlines.
-   Kitchen capacity checks before accepting commitments.
-   Restaurant confirmation of menu availability.
-   Controlled order changes with audit history.

**Dependencies:** Phases 12--16; deeper inventory and recipe integration
in Phases 21--22.

**Exit criteria:** Accepted orders and scheduled meal commitments
generate traceable production and fulfilment work, with capacity and
delivery states visible to authorised users.

## Phase 18 --- Tracking, notifications and customer experience

**Purpose:** Provide consistent, secure visibility and communication
across catering, corporate meals, school meals, reservations and
ordinary orders.

### Tracking

-   Unique references for public requests and approved work.
-   Secure public tracking with appropriate verification.
-   Event catering status.
-   Corporate scheduled-delivery status.
-   School scheduled-delivery status.
-   Reservation status.
-   Payment and outstanding-balance summaries appropriate to the viewer.
-   Delivery status and confirmation.

### Notifications

Use existing notification infrastructure and configured providers for:

-   Request acknowledgement.
-   Quotation issued and updated.
-   Quotation acceptance.
-   Invoice issued.
-   Payment received and receipt available.
-   Deposit deadline reminders.
-   Scheduled delivery reminders.
-   Dispatch and delivery updates.
-   Reservation confirmation and reminders.
-   Rescheduling, cancellation and exception notices.

SMS must remain disabled until provider credentials and controlled
delivery verification are completed. Do not claim SMS delivery when only
an adapter or mocked test exists.

### Customer experience

-   Customer and organisation histories.
-   Reorder and repeat-request conveniences where authorised.
-   Clear status explanations.
-   Accessible loading, empty, success and error states.
-   Mobile-friendly tracking and document views.

**Dependencies:** Phases 12--17 and configured communication
infrastructure.

**Exit criteria:** Customers and organisation representatives can
securely track their own eligible work and receive truthful, auditable
notifications.

## Phase 19 --- Reporting and management oversight

**Purpose:** Provide management with a reliable overview of commercial
performance and operational delivery.

### Reports

-   Event catering requests, quotations and revenue.
-   Corporate and school meal programmes.
-   Scheduled production and delivery.
-   Reservation volume and venue utilisation.
-   Quotations awaiting response.
-   Invoices and outstanding balances.
-   Payments and allocations.
-   Refunds and adjustments where supported by the existing financial
    system.
-   Delivery performance.
-   Customer activity.
-   Operational exceptions.

### Dashboard principles

-   Role-specific dashboards.
-   Date filtering and comparisons.
-   Drill-down to authorised source records.
-   Downloadable reports where appropriate.
-   Consistent currency and financial definitions.
-   No mixing of planned revenue, issued invoices, allocated payments
    and cash received.
-   No disclosure across customer or organisation boundaries.

**Dependencies:** Phases 12--18 and the existing financial foundation.

**Exit criteria:** Report totals reconcile to their source records and
permissions prevent unauthorised access to financial or organisational
data.

## Phase 20 --- Customer CRM, loyalty and marketing

**Purpose:** Strengthen customer relationships and repeat business
across ordinary restaurant orders, catering, reservations and
institutional services.

### CRM capabilities

-   Unified customer profile.
-   Customer categories such as individual, corporate, school, event
    customer and VIP.
-   Order, catering, reservation and service history.
-   Customer feedback and satisfaction ratings.
-   Customer segmentation.
-   Customer activity and spending history.
-   Customer lifetime-value analysis, using clearly defined financial
    measures.

### Loyalty and promotions

-   Loyalty points for eligible purchases.
-   Reward redemption.
-   Promotional vouchers.
-   Birthday and anniversary offers where customers have supplied
    relevant information and consent.
-   Referral rewards.
-   Promotional campaigns.
-   Customer communication preferences and opt-out controls.

### Safeguards

-   Define which transactions qualify for points.
-   Avoid awarding points on failed, reversed or refunded amounts.
-   Prevent duplicate reward issuance and redemption.
-   Respect customer privacy and communication consent.
-   Keep marketing actions separate from transactional notifications.

**Dependencies:** Customer identity, order/payment history, Phase 18
notifications and Phase 19 reporting.

**Exit criteria:** Customer engagement and loyalty operations are
auditable, consent-aware and financially consistent.

## Phase 21 --- Inventory, procurement and supplier management

**Purpose:** Connect purchasing and stock control to recipes, production
and confirmed demand.

### Inventory

-   Ingredient and finished-product records.
-   Units of measure and conversions.
-   Stock locations.
-   Stock quantities and movements.
-   Minimum stock thresholds.
-   Expiry and batch tracking.
-   Wastage, spoilage and adjustment records.
-   Stock counts and reconciliation.
-   Stock alerts.

### Procurement and suppliers

-   Supplier registration and profiles.
-   Supplier performance history.
-   Purchase requisitions.
-   Purchase orders.
-   Goods received.
-   Supplier invoices and balances.
-   Purchase approvals.
-   Delivery discrepancies.

### Demand connection

Use confirmed orders and approved production schedules to estimate stock
requirements. For example, a confirmed 200-portion meal order may
produce an ingredient requirement estimate once the recipe and yield are
configured.

Do not automatically deduct ingredients merely because a quotation or
unconfirmed request exists. Define the correct reservation, production
and consumption events.

**Dependencies:** Phase 17 production planning and Phase 22 recipe
management.

**Exit criteria:** Stock movements are traceable, purchasing is
auditable and production demand can be compared with available stock.

## Phase 22 --- Recipe management, costing and profitability

**Purpose:** Establish reliable recipe standards and understand the cost
and margin of each meal or menu item.

### Recipe management

-   Recipe and version management.
-   Ingredient quantities and units.
-   Yield and serving size.
-   Preparation instructions.
-   Ingredient substitutions.
-   Allergen and dietary attributes.
-   Packaging requirements.

### Costing

-   Ingredient cost per recipe.
-   Cost per serving.
-   Packaging costs.
-   Configurable labour and overhead allocation.
-   Price and cost history.
-   Gross margin calculations.
-   Menu profitability comparisons.
-   Impact analysis when ingredient prices change.

### Controls

-   Approved recipe versions.
-   Traceability from production to the recipe version used.
-   Clear distinction between estimated and actual costs.
-   No automatic selling-price change without authorised approval.

**Dependencies:** Phase 21 inventory and supplier pricing; Phase 14
dietary and allergen model; Phase 17 production.

**Exit criteria:** Authorised staff can maintain recipes and management
can review traceable meal costs and profitability.

## Phase 23 --- Kitchen Display System and advanced kitchen operations

**Purpose:** Provide a central kitchen command centre for ordinary
orders, catering, corporate meals, school meals and reservation-related
food service.

### Kitchen operations

-   Live preparation queues.
-   Kitchen display screens.
-   Preparation stations by food category.
-   Assigned staff and responsibilities.
-   Preparation deadlines and priorities.
-   Batch cooking.
-   Bulk production runs.
-   Special dietary meal identification.
-   Packaging and labelling.
-   Quality-control checks.
-   Completion and handover.
-   Delayed order alerts.

### Real-time behaviour

Reuse the existing Reverb/Echo infrastructure where suitable. Handle
reconnects, stale updates and duplicate events safely. The operational
state must remain persisted in the backend; real-time messages are
notifications of state changes, not the authoritative record.

**Dependencies:** Phase 17 production and fulfilment; Phase 14 dietary
requirements; Phase 22 recipes.

**Exit criteria:** Kitchen staff can work from live, prioritised
production queues, and completion/quality states are reliably recorded.

## Phase 24 --- Delivery fleet and dispatch management

**Purpose:** Extend delivery coordination into driver, vehicle, route
and proof-of-delivery management.

### Fleet and drivers

-   Driver profiles and status.
-   Vehicle/motorcycle records.
-   Assignment and availability.
-   Delivery workload.
-   Driver performance.

### Dispatch

-   Delivery assignment.
-   Multiple delivery stops.
-   Route planning and sequencing.
-   Scheduled deliveries for corporate and school programmes.
-   Multiple delivery locations.
-   Dispatch status and exceptions.
-   Failed delivery and return workflows.

### Proof of delivery

-   OTP confirmation, signature or photograph where appropriate.
-   Recipient and timestamp.
-   Delivery exception reason.
-   Partial delivery confirmation.
-   Handover records.

### Location and privacy

Live location tracking may be added only where supported, authorised and
governed by an appropriate privacy policy. Do not assume continuous
tracking is required.

**Dependencies:** Phase 17 fulfilment, Phase 18 tracking and existing
delivery infrastructure.

**Exit criteria:** Dispatch assignments, delivery stops and proof of
delivery are traceable and reportable.

## Phase 25 --- Advanced financial management enhancements

**Purpose:** Extend the existing financial foundation for broader
restaurant and institutional operations without creating a second
accounting system.

### Potential capabilities

-   Income and expense categorisation.
-   Accounts receivable.
-   Accounts payable.
-   Approved customer credit limits.
-   Supplier balances.
-   Partial payments and outstanding invoices.
-   Cash, gateway and bank reconciliation.
-   Profit and loss reporting.
-   Cost-centre reporting.
-   Tax and statutory charge configuration.
-   Refund and cancellation tracking.
-   Financial approval workflows.

### Financial integrity

-   Distinguish revenue from customer deposits and money received.
-   Distinguish invoices from payment transactions and allocations.
-   Preserve append-only audit/ledger principles where established.
-   Prevent duplicate settlement, allocation, refund or credit
    operations.
-   Maintain currency and precision rules.
-   Reconcile reports to canonical source records.
-   Respect existing Stage 4A/4B and subsequent financial architecture.

The exact accounting scope, statutory requirements and approval policies
must be specified before implementation. This phase must not silently
claim to be a full statutory accounting package unless that scope is
separately defined.

**Dependencies:** Existing financial foundations, Phase 16
commercial/payment workflows and Phase 19 reporting.

**Exit criteria:** Approved financial enhancements reconcile to
canonical transactions and documents without changing historical
financial meaning.

## Phase 26 --- Contracts, subscriptions and recurring meal services

**Purpose:** Formalise long-running corporate and school service
relationships and recurring meal commitments.

### Contract capabilities

-   Contract start and end dates.
-   Agreed menu and pricing terms.
-   Delivery schedules.
-   Contracted quantities and minimum orders.
-   Billing frequency.
-   Approved credit terms.
-   Contract renewals and expiry reminders.
-   Service-level agreements.
-   Quantity and attendance adjustments.
-   Monthly or weekly performance reports.

### Recurring meal services

-   Recurring meal plans.
-   Weekly or monthly schedules.
-   Menu cycles.
-   Quantity confirmation.
-   Cut-off and amendment rules.
-   Individual delivery occurrences.
-   Pause, resume and termination workflows.
-   Billing and payment integration.

Do not duplicate Phase 13/14 weekly schedule functionality. This phase
formalises recurring commitments and service agreements around the
earlier operational capabilities.

**Dependencies:** Phases 13, 14, 16, 17 and 18.

**Exit criteria:** Authorised organisations can manage approved
recurring service agreements and their individual meal/delivery
occurrences with clear financial and operational history.

## Phase 27 --- AI-assisted forecasting and business intelligence

**Purpose:** Introduce decision-support tools that help management
forecast demand and interpret business information.

### Candidate capabilities

-   Ingredient demand forecasting.
-   Production workload forecasting.
-   Purchasing suggestions.
-   Menu planning assistance.
-   Sales and profitability analysis.
-   Reservation and event demand trends.
-   Management questions in natural language.
-   Operational anomaly and delay summaries.

### Human oversight and safety

-   AI suggestions are advisory.
-   No automatic price changes.
-   No automatic payment approval.
-   No automatic refunds or credit adjustments.
-   No overriding allergy or food-safety restrictions.
-   No automatic supplier purchase without authorised approval.
-   Show source data, assumptions and confidence/limitations.
-   Enforce the same user permissions as the underlying data.
-   Avoid exposing customer or student personal data unnecessarily.

**Dependencies:** Reliable data from Phases 19--26.

**Exit criteria:** Forecasts and analytical assistance are explainable,
permission-aware and demonstrably useful without autonomously executing
consequential business actions.

## Phase 28 --- Comprehensive integration and quality assurance

**Purpose:** Validate the complete expanded platform as one coherent
system.

### Integration coverage

-   Existing Phases 1--10 regression.
-   Phase 11 identity, organisation and financial foundations.
-   Event catering.
-   Corporate weekly meals.
-   School meals and dietary requirements.
-   Reservations and venue booking.
-   Quotations, invoices and payments.
-   Production and fulfilment.
-   Tracking and notifications.
-   CRM and loyalty.
-   Inventory and procurement.
-   Recipes and costing.
-   Kitchen display.
-   Fleet and dispatch.
-   Financial management.
-   Contracts and recurring services.
-   AI-assisted reporting.

### Quality and safety

-   End-to-end workflows.
-   Backend authorization and tenant/organisation isolation.
-   Customer privacy and public tracking security.
-   Financial integrity and idempotency.
-   Concurrent payment allocation and reservation tests.
-   Database integrity and migration review.
-   Real-time event delivery and reconnect behaviour.
-   API validation and error handling.
-   Performance and caching.
-   Accessibility.
-   Responsive browser verification.
-   Light, Dark and System theme verification.
-   Backup and restoration validation.
-   Security and dependency review.

### Required test environments

Use isolated disposable test environments. Identify the database
connection before any test operation that can write or reset data. Never
use `erm_db`. Never use the protected application database for
destructive test setup. MySQL-specific financial and concurrency
behaviour must be tested on the target MySQL version; SQLite results
alone are not proof of MySQL concurrency compatibility.

**Exit criteria:** Critical workflows pass with reproducible evidence,
blocking defects are resolved, and the owner receives a consolidated
acceptance report.

## Phase 29 --- Final documentation and deployment readiness

**Purpose:** Prepare the completed platform for controlled operational
handover and production deployment.

### Documentation

-   Updated technical architecture.
-   Database and data relationship documentation.
-   API and integration documentation.
-   Role and permission matrix.
-   Administrator guide.
-   Customer and organisation user guides.
-   Kitchen and production procedures.
-   Reservation and venue procedures.
-   Delivery and dispatch procedures.
-   Financial operating procedures.
-   Backup and recovery runbooks.
-   Environment and configuration guide.
-   Troubleshooting and support procedures.

### Deployment readiness

-   Environment configuration review.
-   Secrets and credential handling.
-   Database migration plan.
-   Media and file storage plan.
-   Queue and scheduler configuration.
-   Reverb and real-time infrastructure.
-   Payment gateway production configuration.
-   SMS/email provider configuration.
-   Backup schedule and retention.
-   Tested restoration procedure.
-   Monitoring and alerting.
-   Rollback and incident response.
-   Staff training and operational readiness.
-   Final production acceptance.

No production deployment should occur until the owner separately
approves the deployment plan and confirms the production environment and
operational policies.

**Exit criteria:** Documentation is complete, recovery is tested,
production configuration is reviewed and the owner has explicitly
approved deployment readiness.

------------------------------------------------------------------------

# 6. Cross-platform business rules

The following rules apply across the relevant modules. They are shared
design directions; exact operational values must be configured and
approved by the restaurant.

  -----------------------------------------------------------------------
  Area                                Shared rule
  ----------------------------------- -----------------------------------
  Customer access                     Hybrid public and authenticated
                                      access

  Organisation access                 Multiple authorised representatives
                                      with role-appropriate permissions

  Advance notice                      Configurable minimum preparation
                                      time

  Order cut-off                       Configurable submission and
                                      amendment deadlines

  Kitchen capacity                    Do not accept commitments beyond
                                      configured available capacity

  Menu availability                   Restaurant confirms availability

  Menu ownership                      Customer/organisation or restaurant
                                      may propose menus; restaurant
                                      approves availability

  Pricing                             Restaurant reviews and approves
                                      bulk-order pricing

  Catering payment                    Custom deposit per approved
                                      quotation, with other authorised
                                      payment terms

  Reservation payment                 Percentage deposit configured per
                                      reservation, with optional category
                                      defaults

  Order changes                       Controlled changes with audit
                                      history

  Cancellations                       Defined cancellation and refund
                                      policies integrated with existing
                                      financial controls

  Delivery                            Individual scheduled deliveries
                                      tracked independently

  Dietary rules                       Structured general and individual
                                      requirements; allergy is distinct
                                      from preference

  Food safety                         No unsupported allergen-free
                                      promise; safety-critical
                                      instructions require appropriate
                                      controls

  Security                            Existing RBAC and backend
                                      authorization

  Design                              Shared Light, Dark and System
                                      themes

  Responsiveness                      Desktop, laptop, tablet and mobile

  Audit                               Financial and consequential
                                      operational changes are traceable
  -----------------------------------------------------------------------

------------------------------------------------------------------------

# 7. Universal design and user experience requirements

The universal design system is a platform-wide requirement, not a
separate late-stage visual refresh.

## 7.1 Theme modes

All application areas must support:

-   Light mode.
-   Dark mode.
-   System mode.
-   User-selectable preference.

Use shared global color tokens, typography, spacing, component
conventions and interaction patterns. Avoid isolated module-specific
palettes that break consistency.

## 7.2 Responsive targets

Design and test for:

-   Desktop.
-   Laptop.
-   Tablet.
-   Mobile phones.

Mobile should feel intentionally designed rather than like a compressed
desktop page.

### Mobile requirements

-   Appropriate mobile navigation, drawers or bottom navigation.
-   Touch-friendly controls.
-   Adapted forms and date/time pickers.
-   Mobile-friendly tables, lists and calendars.
-   Easy access to frequent actions.
-   Correct mobile keyboard behaviour.
-   No unintended horizontal overflow.
-   Optimised food and gallery images.
-   Clear loading and transition behaviour.

## 7.3 Visual language

-   Public restaurant pages may be more expressive and photography-led.
-   Organisation portals should make schedules, quantities, documents
    and approvals easy to understand.
-   Staff interfaces should prioritise speed and operational clarity.
-   Administrative interfaces should be clean, professional and
    information-dense without being overwhelming.
-   All areas must share the same underlying design tokens and theme
    behaviour.

## 7.4 Accessibility

Maintain readable contrast, keyboard access, clear focus states,
semantic controls, reduced-motion support and accessible error messages.

------------------------------------------------------------------------

# 8. Shared domain architecture and integration boundaries

The platform should maintain separate business workflows where they are
genuinely different while sharing common foundations.

  -----------------------------------------------------------------------
  Shared foundation                   Business areas using it
  ----------------------------------- -----------------------------------
  Customer identity                   Public customers, event customers,
                                      individual restaurant customers

  Organisation and membership         Corporate and school portals

  Order foundation                    Ordinary orders, catering,
                                      corporate meals, school meals and
                                      relevant reservation food orders

  Commercial documents                Catering, corporate, school and
                                      reservation quotations/invoices

  Financial transactions and          All payable business areas
  allocations                         

  Notification infrastructure         Customers, organisations, staff and
                                      operational alerts

  Production and fulfilment           Ordinary orders, catering,
                                      corporate and school meals

  Dietary and allergen model          School meals, corporate meals and
                                      event catering

  Reservation availability            Tables, combined tables, private
                                      areas and whole venue

  Inventory and recipes               Menu, production and purchasing

  Audit and RBAC                      All authenticated and consequential
                                      operations

  Universal design system             Public, customer, organisation,
                                      staff and admin interfaces
  -----------------------------------------------------------------------

The shared foundation must not erase important differences. For example:

-   Catering uses a custom deposit amount per approved quotation.
-   Reservations use a configurable percentage per reservation.
-   A quotation is not an invoice.
-   An invoice is not a payment transaction.
-   A payment transaction is not automatically a fully settled invoice.
-   A weekly meal plan is not the same thing as an individual delivery
    occurrence.
-   A dietary preference is not the same thing as an allergy.
-   A reservation request is not a confirmed reservation.
-   A temporary reservation hold is not a paid confirmed booking.

------------------------------------------------------------------------

# 9. Programme-wide safety, data and financial controls

## 9.1 Database protection

-   Never inspect or modify `erm_db`.
-   Do not use the protected application database for destructive test
    setup.
-   Identify and verify the exact database connection before every
    database operation that can write, migrate, seed or reset data.
-   Use isolated disposable databases for tests.
-   Use target-version MySQL for financial concurrency and
    database-specific verification.
-   Do not represent SQLite testing as proof of MySQL concurrency
    behaviour.
-   Production/application migrations require the appropriate separate
    authorization.

## 9.2 Financial controls

-   Use existing payment gateway verification.
-   Never trust browser redirects or frontend success messages as proof
    of payment.
-   Use idempotency and duplicate-operation protection.
-   Prevent over-allocation and over-refund.
-   Keep payment status distinct from order, reservation and fulfilment
    status.
-   Preserve transaction, allocation, credit and audit history.
-   Use transaction locking and appropriate database constraints for
    concurrent financial operations.
-   Do not invent fees, deposit amounts, taxes, cancellation charges or
    credit terms.

## 9.3 Authorization and privacy

-   Enforce all permissions on the backend.
-   Do not rely on hidden frontend controls.
-   Enforce customer and organisation record ownership.
-   Prevent cross-organisation disclosure.
-   Limit student and dietary information to authorised roles.
-   Protect public tracking references with suitable verification.
-   Keep sensitive financial details visible only to authorised users.

## 9.4 Food safety

-   Structure allergen and ingredient data.
-   Distinguish preference from allergy.
-   Identify special meals throughout production and handover.
-   Require operational confirmation for safety-critical instructions.
-   Never claim allergen-free preparation without verified restaurant
    controls.

## 9.5 Recovery and continuity

Maintain encrypted backups of the database, uploaded media and necessary
configuration. Preserve recovery-critical secrets securely. Test
restoration in isolation and document the procedure. A backup is not
considered verified until restoration has been demonstrated.

------------------------------------------------------------------------

# 10. Phase execution and acceptance protocol

Every phase must follow this controlled process.

1.  **Confirm scope:** Identify the exact phase, deliverables,
    dependencies and exclusions.
2.  **Targeted discovery:** Inspect only the existing files, models,
    routes, services, migrations and tests needed for that phase.
3.  **Plan:** Present any missing business rules, architectural
    conflicts or owner decisions before consequential implementation.
4.  **Authorize:** Obtain explicit owner approval for the phase's
    implementation prompt.
5.  **Implement:** Work within the approved scope and preserve existing
    behaviour.
6.  **Test:** Run focused tests and relevant regression tests in safe
    environments.
7.  **Verify:** Distinguish automated tests, API checks and actual
    browser workflows.
8.  **Report:** List files changed, migrations, configuration, tests,
    limitations and evidence.
9.  **Review:** The owner assesses the report and unresolved issues.
10. **Accept or remediate:** Do not begin the next phase until the owner
    accepts the current phase or explicitly authorizes a narrowly scoped
    remediation.

### Required phase report

Each implementation phase should report:

-   Scope completed.
-   Files created and modified.
-   Database changes and migration status.
-   API and permission changes.
-   Frontend workflows.
-   Automated test commands and results.
-   MySQL-specific evidence where required.
-   Browser and responsive verification.
-   Theme verification.
-   Security and data-integrity evidence.
-   Known limitations and unresolved business rules.
-   Confirmation that excluded phases were not started.
-   Acceptance classification and owner action required.

------------------------------------------------------------------------

# 11. Current position and next phase

## Accepted

-   Existing Phases 1--10 are the preserved application foundation.
-   Phase 11B.5 --- Customer Identity and Organisation Foundation.
-   Phase 11B.6 --- Commercial Documents and Financial Architecture,
    including DEC-03 and DEC-08.

## Next in the master sequence

**Phase 12 --- Event Catering and Bulk Orders.**

Phase 12 is the next functional phase in the consolidated roadmap.
Before implementation, the project owner should authorize a Phase
12-specific execution prompt. That prompt should include only the
necessary targeted discovery, implementation, tests and acceptance
evidence.

## Later phases

Phases 13--29 remain sequenced future work. Their inclusion in this
roadmap is not blanket authorization to begin them.

------------------------------------------------------------------------

# 12. Roadmap approval record

This document consolidates the decisions and roadmap supplied by the
project owner.

The following decisions are established in the supplied scope:

-   Hybrid public and authenticated customer access.
-   Corporate and school organisation portals with authorised
    representatives.
-   Custom fixed deposit amounts for catering quotations, with other
    authorised payment terms.
-   Reservation deposits configurable as a percentage per reservation.
-   Optional category defaults and per-reservation overrides.
-   Table, multiple-table and whole-venue reservations.
-   Shared production and fulfilment foundations.
-   General and individual dietary requirements, with allergy safety
    controls.
-   Universal Light, Dark and System theme modes.
-   Responsive desktop, laptop, tablet and mobile experience.
-   Long-term expansion into CRM, inventory, recipes, kitchen display,
    fleet, advanced finance, contracts and AI-assisted business
    intelligence.

**Document status:** Consolidated master roadmap prepared from the
supplied project scope and decisions. The owner controls formal approval
of this document and separate authorization of each implementation
phase.

**End of document.**
