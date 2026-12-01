# Documentation Index

## Current operating documentation

- [Features and Operations](FEATURES-AND-OPERATIONS.md) — Current public ordering, QR, delivery, payment, branding, admin, theme, and release checks.
- [Paystack Gateway Setup](PAYMENT-GATEWAY-SETUP.md) — Merchant key configuration, checkout flow, webhook, deployment requirements, and troubleshooting.
- [Installation Guide](INSTALLATION-GUIDE.md) — Local setup, database migration, frontend build, and deployment pointers.
- [Broadcasting Deployment](broadcasting-deployment.md) — Local Reverb, WebSocket/TLS proxy, hosted broadcaster fallback, and monitor troubleshooting.
- [API Documentation](API-DOCUMENTATION.md) — Current public and authenticated API routes.
- [Database Schema](DATABASE-SCHEMA.md) — Current business tables, including payment gateway/order fields.
- [Architecture](ARCHITECTURE.md) — Application structure, data flow, and security boundaries.
- [Project Overview](PROJECT-OVERVIEW.md) — Current product scope and stack.
- [Implementation Log](IMPLEMENTATION-LOG.md) — Implementation history and verification notes.
- [Payment Result and Order Tracking](PAYMENT-RESULT-AND-ORDER-TRACKING.md) — Verified payment return, customer tracking, and public read caching.
- [Phase 2 Caching, Tracking and Chat](PHASE-2-CACHING-TRACKING-CHAT.md) — Authenticated cache rules, Reverb tracking, chat permissions, APIs, attachments, and verification.
- [Customer Management](CUSTOMER-MANAGEMENT.md) — Customer Support → Customers: listing, search, filters, CRUD, detail modal, archive/restore, `customers.*` permissions and financial-data restrictions.
- [Stage 4C Implementation and Acceptance Report](STAGE-4C-IMPLEMENTATION-AND-ACCEPTANCE-REPORT.md) — Refunds, credit notes and customer credit reversals: independent verification, database-safety audit, D1–D13 matrix, defects and remediation, SQLite/MySQL 8.4.13 evidence, responsive browser acceptance and provider capability status.
- [Stage 4C Owner Decision Register](STAGE-4C-OWNER-DECISION-REGISTER.md) — D1–D13: original decision, recommended default, implemented behaviour, configuration key, consequences, approval status and current restriction; includes the D10 credit-note linkage options.
- [Stage 4C Design](STAGE-4C-REFUNDS-CREDIT-NOTES-AND-REVERSALS-DESIGN.md) — Historical design record (D1–D13, workflows and risks) preserved from discovery.
- [Stage 4C Initial Report](STAGE-4C-INITIAL-REPORT.md) — Historical discovery report preserved from discovery.

## Stage 4B + Stage 4C integration

- [Stage 4B + 4C Integration Validation Report](STAGE-4BC-INTEGRATION-REPORT.md) — Integration branch, conflicts and resolutions, corrections F1–F8, migration inventory, per-stage and combined test results, MySQL 8.4 up/down evidence, cross-stage invariants, remaining defects.
- [Stage 4B Outstanding Scope Reconciliation](STAGE-4B-OUTSTANDING-SCOPE-RECONCILIATION.md) — Stage 4B gaps, protected-database guard defect, duplicate-implementation and migration-rollback findings, and the conflicts anticipated with Stage 4C.

## Stage 4D — Financial reporting and reconciliation (design)

- [Stage 4D Initial Discovery Report](STAGE-4D-INITIAL-DISCOVERY-REPORT.md) — Branch and PR state, Stage 4A/4B/4C presence, authoritative financial sources, existing reports, findings G1–G13, provider settlement capability, classification.
- [Stage 4D Design](STAGE-4D-FINANCIAL-REPORTING-AND-RECONCILIATION-DESIGN.md) — Modules A–G, financial position identities, API surface, additive schema, aggregation rules, performance plan, risks.
- [Stage 4D Financial Metrics Register](STAGE-4D-FINANCIAL-METRICS-REGISTER.md) — Every metric with formula, source, inclusion/exclusion, currency treatment and date basis.
- [Stage 4D Permissions Matrix](STAGE-4D-PERMISSIONS-MATRIX.md) — Existing financial permissions, proposed reporting permissions, role matrix, route enforcement.
- [Stage 4D Stage 4C Dependency Matrix](STAGE-4D-STAGE-4C-DEPENDENCY-MATRIX.md) — Which reports depend on which Stage 4C artifacts, integration contracts, missing-dependency behaviour.
- [Stage 4D Implementation Breakdown](STAGE-4D-IMPLEMENTATION-BREAKDOWN.md) — Phases 4D-0…4D-8 with deliverables, exit criteria and dependency graph.
- [Stage 4D Testing and Acceptance Strategy](STAGE-4D-TESTING-AND-ACCEPTANCE-STRATEGY.md) — Invariants, per-module acceptance, permissions, exports, performance, responsive acceptance.
- [Stage 4D Owner Decision Register](STAGE-4D-OWNER-DECISION-REGISTER.md) — D1–D14 with options, recommendations, blocking status and approval record.

## Phase 12 — Event catering and bulk orders

- [Phase 12 Design](PHASE-12-EVENT-CATERING-AND-BULK-ORDERS-DESIGN.md) — Existing components reused, schema additions, lifecycle mapping, permissions, missing business rules and test strategy.
- [Phase 12 Implementation Report](PHASE-12-EVENT-CATERING-AND-BULK-ORDERS-IMPLEMENTATION-REPORT.md) — Workflows, migrations, payment/confirmation evidence, test and build results, limitations and requirement classification.
- [Phase 12 Verification Report](PHASE-12-VERIFICATION-REPORT.md) — Signed-in admin/customer screen verification, MySQL 8.4 suite run, order-confirmation concurrency run, the invoice-link defect found and fixed, and the outstanding owner decisions.

## Historical phase references

Files named `PHASE-*.md` preserve decisions and implementation details from their original development phase. Some phase statements predate later updates. Use the current operating documents and `php artisan route:list --path=api` as the source of truth for the present system behavior.

- [Stage 4B Deposits and Customer Credit Acceptance Report](STAGE-4B-DEPOSITS-AND-CREDIT-ACCEPTANCE-REPORT.md) — Delivered deposit workflows, credit ledger invariants, verification results, and deferred items.
- [Stage 4B Authenticated Browser Acceptance Report](STAGE-4B-AUTHENTICATED-BROWSER-ACCEPTANCE-REPORT.md) — Email-or-phone customer login, both-contact verification gate, authenticated browser acceptance, PR #1 diff review, and outstanding dependencies.

## Phase 20 — Customer CRM, loyalty and marketing

- [Phase 20 Discovery and Design](PHASE-20-DISCOVERY-AND-DESIGN.md) — Verified baseline, proposed CRM/loyalty/voucher/consent/campaign models, work packages, risks and the documentation plan.
- [Phase 20 Owner Decision Register](PHASE-20-OWNER-DECISIONS.md) — C1–C6, L1–L11, V1–V7, M1–M6, R1–R4, B1–B3: options, recommended defaults, what ships while a row is open, and §10 mapping the five approved answers to the code.
- [Phase 20 Loyalty Rules](PHASE-20-LOYALTY-RULES.md) — Approved earning basis and rate, reversal on confirmed refunds, expiry and adjustment state, the disabled reward catalogue, ledger model and tests.
- [Phase 20 API](PHASE-20-API.md) — Every implemented customer and admin endpoint with its permission, parameters and enforced rule.
- [Phase 20 Implementation Report](PHASE-20-IMPLEMENTATION-REPORT.md) — What shipped, migrations, services, permissions, frontend routes, SQLite/MySQL test results, browser evidence, limitations and cleanup.

## Phase 21 — Inventory, procurement and supplier management (discovery)

- [Phase 21 Discovery and Design](PHASE-21-DISCOVERY-AND-DESIGN.md) — Verified baseline, absence of any existing stock/supplier module, proposed inventory/procurement/supplier models, stock movement and procurement lifecycles, batch/expiry, stock-count concurrency, demand and financial integration, permission model, migration and test strategy, honest recovery status, risks.
- [Phase 21 Owner Decision Register](PHASE-21-OWNER-DECISIONS.md) — S1–S14, P1–P9, R1, T1 (25 decisions): question, options, consequences, recommended default, blocked capability, independent-continuation status and approval record. All rows open.
- [Phase 21 Implementation Plan](PHASE-21-IMPLEMENTATION-PLAN.md) — Gates before the first migration, work packages P21.1–P21.10 with migrations, permissions, APIs, frontend, tests and exit criteria, sequence, database strategy and definition of done.
- [Phase 21 Dependency Register](PHASE-21-DEPENDENCY-REGISTER.md) — Verified internal dependencies, forward dependencies (Phase 22 recipes, Phase 25 payables), decision gates, operational/environment dependencies, integration contracts, blockers and work-package matrix.
