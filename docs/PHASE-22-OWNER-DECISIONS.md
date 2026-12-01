# Phase 22 — Owner Decision Register

**Phase:** 22 — Recipe Management, Bill of Materials, Ingredient Requirements and Recipe Costing
**Status:** **awaiting owner approval** — no consequential behaviour is implemented before a decision is recorded here
**Date:** 2026-12-01
**Companion:** `PHASE-22-DISCOVERY-AND-DESIGN.md`

The phase is authorised, but authorisation is not the same as a policy decision. Each entry below
states what the code does today, the proposed behaviour, the alternatives, the operational and the
inventory/financial consequences, a recommended safe default, and whether the decision blocks work.

**Nothing in Phase 22 that depends on an open decision has been built.** Every recommendation is a
proposal, not an implemented fact.

## How to approve

Record the approval in the `Owner decision` line of each entry (or reply approving the recommended
defaults wholesale). A decision marked **BLOCKING** stops the feature named in its `Blocks` field;
the rest of the phase proceeds independently.

---

## Summary

| ID | Subject | Recommended default | Blocks |
|---|---|---|---|
| R1 | Recipe ownership and scope | Global restaurant recipes | schema, P22.2 |
| R2 | Recipe lifecycle | `draft → submitted → approved`, plus `archived`; no separate "active" flag | schema, P22.2 |
| R3 | Recipe approval | Approver must differ from the submitter; approved versions immutable | P22.2 |
| R4 | Recipe versioning | Immutable numbered versions; edits fork a new draft; prospective only | schema, P22.3 |
| R5 | Recipe yield | `yield_quantity` + `yield_unit_id` + optional `portion_count` | schema, P22.3 |
| R6 | Ingredient precision | `18,3` quantities, `18,4` unit cost, `18,2` money, BCMath | P22.3 |
| R7 | Preparation loss / wastage | **Deferred** — no loss factor in Phase 22 | costing accuracy, requirements |
| R8 | Costing method | Latest accepted goods-receipt unit cost, converted to base unit | P22.6 |
| R9 | Currency and tax | Single currency per cost; no tax/freight/overhead allocation | P22.6 |
| R10 | Cost updates | Snapshot on approval + explicit recalculation | P22.6 |
| R11 | Confirmed order requirements | Reuse `DemandPlanningService` windows verbatim | P22.4 |
| R12 | Production consumption | **Manual issue** by authorised staff through the ledger | P22.7 |
| R13 | Partial production | Scale by completed quantity; per-issue idempotency | P22.7 |
| R14 | Substitutions | **Deferred** — not in Phase 22 | none (optional) |
| R15 | Allergens and dietary | Controlled vocabulary + explicit "not verified" state | schema, P22.3 |
| R16 | Cost and menu pricing | Estimate batch/portion cost and margin; never write a menu price | P22.6 |
| R17 | Deletion and archival | Archive only; versions and references never deleted | schema |
| R18 | Stock shortage handling | Report only; no automatic requisition, PO or transfer | P22.5 |

---

## R1 — Recipe ownership and scope

**Existing implementation.** The application has one restaurant and no branch/branch-scoped data
model. `stock_locations` are *storage* locations (dry store, cold room), not trading branches. No
existing table carries an organisation or location scope for kitchen operations.

**Proposed behaviour.** Recipes are **global restaurant recipes**. A recipe belongs to the single
restaurant; stock availability is still evaluated per `stock_location`, so a recipe is shared while
its ingredients are located. No per-location copy of a recipe exists, so one location can never
overwrite another's operational recipe.

**Alternatives.**
1. Location-specific recipes (a recipe row per location) — duplicates every recipe, and a price/cost
   change has to be applied N times.
2. Global recipe + optional per-location override rows — correct long term, but needs an override
   resolution rule and a UI for it; premature for one kitchen.
3. Both from day one — highest complexity, no current requirement.

**Operational consequences.** One source of truth for how a dish is made. If the business later opens
a second kitchen with different portioning, an override layer must be added (an additive migration,
not a rewrite).

**Inventory and financial consequences.** None directly: stock is already location-scoped, and cost
is an operational estimate at restaurant level.

**Recommended default.** Global recipes (option 0). Add an explicit `scope` column defaulted to
`global` so a future override layer is additive rather than a breaking migration.

**Blocks.** The recipe schema and P22.2.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R2 — Recipe lifecycle

**Existing implementation.** Phase 21 uses `draft → submitted → approved | rejected`, with
`cancelled` from `draft`, and immutable records after approval. Stock counts use
`counting → submitted → approved | rejected`. There is no "active" state anywhere in the codebase.

**Proposed behaviour.** `draft → submitted → approved`, plus `rejected` (back to the author, editable)
and `archived`. **"Active" is derived**: a recipe is operationally active when it has an approved
current version and is linked to a menu item. Introducing a separate stored `active` flag would create
a second, conflicting definition of readiness.

**Alternatives.**
1. Add an explicit `active`/`inactive` toggle — two sources of truth ("approved" and "active") that can
   disagree.
2. No `submitted` step (draft → approved) — loses the review gate the rest of the admin uses.
3. Draft/submitted/approved/active/inactive/archived — six states where four do the same work.

**Operational consequences.** A recipe cannot be used for requirements or costing until an approved
version exists. Rejection returns it to the author with a reason, exactly like a requisition.

**Inventory and financial consequences.** Only an approved version can produce a requirement or a
cost snapshot, which is what keeps historical calculations reproducible.

**Recommended default.** `draft | submitted | approved | rejected | archived`, with "active" derived.

**Blocks.** Schema and P22.2.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R3 — Recipe approval

**Existing implementation.** Separation of duties is already the house rule: a requisition creator
cannot approve it, a stock-count submitter cannot approve it, and a PO creator cannot approve it. The
`permission:` middleware is OR-based, so duties are expressed as distinct slugs and re-checked in the
service.

**Proposed behaviour.**
- `recipes.create` / `recipes.update` / `recipes.manage_ingredients` — author a draft.
- `recipes.submit` — submit a complete draft for review.
- `recipes.approve` — approve or reject; **the approver must not be the submitter or the version's
  author**, even if they hold both permissions.
- An approved version is immutable; any change forks a new draft version (R4).

**Alternatives.**
1. Allow self-approval for small kitchens — breaks the pattern every other Phase 21 document follows
   and removes the only control on a recipe that drives costing.
2. Allow direct editing of an approved version — destroys the historical traceability the phase
   explicitly requires.

**Operational consequences.** A single-person kitchen needs two accounts to change an approved recipe.
If that is impractical, the alternative is to grant `recipes.approve` to a second person rather than
to weaken the rule.

**Inventory and financial consequences.** The approval gate is what makes an approved version safe to
use for requirement calculation and cost snapshots.

**Recommended default.** Independent approver, enforced in the service as well as by permission.

**Blocks.** P22.2 (approval workflow) and therefore everything downstream.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R4 — Recipe versioning

**Existing implementation.** Phase 21 has immutable-after-approval records (purchase orders) and
append-only histories (requisitions events, stock movements). There is no versioning pattern yet.

**Proposed behaviour.** Every recipe keeps an immutable, sequentially numbered version.
- Editing an approved recipe creates a **new draft version** (`v2`) that copies the current approved
  version as its starting point; `v1` is untouched.
- Approving `v2` makes it the current version **prospectively**.
- Requirement runs and production issues store the exact `recipe_version_id` they used, so a
  historical order or completed job keeps its original recipe.
- A version number is unique per recipe (`recipes.id + version_number`).

**Alternatives.**
1. Mutate a single recipe row and keep an audit log — the log is not a reproducible basis for a
   historical requirement.
2. Version the whole recipe (a new recipe row per version) — breaks the menu association and the
   register.

**Operational consequences.** Staff always edit "the next version"; the current one keeps working
until the new one is approved. Rollback means re-approving an older version's content as a new
version, never rewriting history.

**Inventory and financial consequences.** Requirement and cost history stay reproducible; a recipe
change cannot silently restate a past requirement.

**Recommended default.** Immutable numbered versions, prospective application, version id frozen on
every downstream record.

**Blocks.** Schema and P22.3.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R5 — Recipe yield

**Existing implementation.** Stock quantities are decimal `18,3` in a unit; menu items have no portion
or size concept; production job item quantities are integers.

**Proposed behaviour.** A version carries three yield fields:
- `yield_quantity` (`18,3`) — the quantity the ingredient list produces (e.g. `5.000`);
- `yield_unit_id` — a stock unit (kg, L, portion-count unit, …), so weight, volume and count outputs
  are all expressible;
- `portion_count` (unsigned integer, nullable) — how many servings that yield represents.

`yield_quantity` + `yield_unit_id` is required; `portion_count` is optional and only used for
per-portion figures.

**Alternatives.**
1. Portions only — cannot express "this batch makes 5 kg of stew".
2. Weight/volume only — cannot express "24 portions".
3. A fixed unit per recipe — the brief explicitly warns against assuming one output type.

**Operational consequences.** A recipe can be scaled by any output the kitchen actually measures.
Requirement scaling divides the required output by `yield_quantity` **only when the required output
and the yield unit are compatible**; otherwise the requirement is refused with a clear message.

**Inventory and financial consequences.** Scaling never converts across dimensions; a portion-based
requirement against a kg-yield recipe needs `portion_count` (which is exactly why it exists).

**Recommended default.** All three fields, with `yield_quantity` + unit required and `portion_count`
optional.

**Blocks.** Schema and P22.3.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R6 — Ingredient quantity precision

**Existing implementation.** `Decimal` (BCMath, half-up) with quantities `18,3`, unit costs `18,4`,
money `18,2`; `stock_movements` store both the entered quantity and the base quantity.

**Proposed behaviour.** Ingredients are stored as `quantity` (`18,3`) in `unit_id` **and**
`base_quantity` (`18,3`) in the item's base unit, computed once at save time through the existing
conversion rules. Calculations run at scale 6 and round half-up only when stored. No float arithmetic
anywhere.

**Alternatives.**
1. Store only the entered quantity and convert on read — a later conversion-factor edit would silently
   change a historical requirement.
2. Use floats — explicitly rejected by the existing architecture.

**Operational consequences.** Entering `250 g` of rice stores `250.000 g` and `0.250 kg`; the ledger
sees the same base quantity whichever unit was typed.

**Inventory and financial consequences.** Rounding happens once, at storage, so a requirement total and
an issue total agree exactly.

**Recommended default.** As described — reuse `Decimal` unchanged.

**Blocks.** P22.3.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R7 — Ingredient wastage and preparation loss

**Existing implementation.** Phase 21 records **actual** wastage and spoilage as ledger movements
(`wastage`, `spoilage`) with a reason. There is no standard loss percentage anywhere, and the phase
brief forbids inventing one.

**Proposed behaviour.** **Defer preparation-loss factors.** A recipe ingredient records the quantity as
issued to the kitchen plus a free-text preparation note ("peel and dice"; "trim 10%"). Expected usable
yield and standard loss percentages are **not** modelled in Phase 22. Actual loss is recorded through
the existing wastage movement, which is the only place a real loss is evidenced.

**Alternatives.**
1. A per-ingredient `loss_percentage` that inflates requirement quantities — invents an unapproved
   operational standard and makes requirements overstate stock need by an unknown margin.
2. A per-ingredient expected-yield factor — same objection, one layer removed.
3. Defer (recommended).

**Operational consequences.** Requirements are "as issued". A kitchen that trims heavily sees that in
its actual wastage records rather than in an assumed factor.

**Inventory and financial consequences.** Requirements will understate real consumption until the owner
defines loss standards. Costing is unaffected (cost follows the issued quantity).

**Recommended default.** Defer; record preparation notes only. Revisit with owner-supplied standards.

**Blocks.** Nothing structurally; it does affect the accuracy claim of requirement totals.

**Owner decision:** ☐ defer as recommended ☐ approved with these standards: ______________________

---

## R8 — Recipe costing method

**Existing implementation.** The only real purchase-cost evidence in the system is:
- `purchase_order_lines.unit_price` (`18,4`) against `unit_id`, on an **approved** purchase order;
- `stock_movements.unit_cost` (`18,4`), written at goods receipt from the approved PO line — i.e. a
  per-item history of **accepted** costs;
- `supplier_invoices.amount` — a document total, not a unit cost, and not allocated to lines.

There is no weighted average, no valuation and no currency conversion.

**Proposed behaviour.** **Latest accepted goods-receipt unit cost**, per stock item:
1. take the most recent `goods_receipt` movement for the item with a non-null `unit_cost` and its
   `unit_id`;
2. convert that unit cost to the item's base unit with the approved conversion factor;
3. if no receipt exists, fall back to the most recent **approved** purchase-order line price;
4. if neither exists, the ingredient has **no verified cost** and the recipe reports no total cost.

The figure is labelled **"estimated ingredient cost"** everywhere. It is an operational estimate, not
stock valuation and not an accounting basis.

**Alternatives.**
1. Weighted average of accepted receipts — smoother, but needs an averaging policy (window, currency
   handling) the owner has not set.
2. Latest approved PO price only — ignores what was actually accepted (rejected/damaged quantities).
3. Manually approved ingredient cost — needs a maintenance screen and an approval trail.
4. Supplier invoice totals divided across lines — the brief explicitly warns against it.

**Operational consequences.** Cost tracks the last real delivery, so a price spike shows immediately.
It can be volatile week to week.

**Inventory and financial consequences.** No stock value is stored, no journal is written, and no
supplier invoice is marked paid. Nothing here can be mistaken for a balance-sheet figure.

**Recommended default.** Latest accepted goods-receipt cost, falling back to the approved PO price,
with an explicit "no verified cost" state.

**Blocks.** P22.6 (all costing and margin work).

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R9 — Currency and tax treatment

**Existing implementation.** `purchase_orders.currency` and `supplier_invoices.currency` are `char(3)`
defaulting to `GHS`. Menu prices carry no currency column and are implicitly GHS, as are loyalty and
commercial documents. No tax, discount, freight or overhead allocation exists anywhere.

**Proposed behaviour.**
- A recipe cost snapshot stores the currency of its cost source; **costs in different currencies are
  never summed** — a mixed-currency recipe reports which ingredients are excluded.
- No tax, supplier discount, delivery charge, packaging or overhead is allocated into an ingredient
  cost. The estimate is the purchase price as recorded.
- Menu-price comparison runs **only** when the cost currency equals the menu currency (GHS); otherwise
  the comparison is shown as unavailable.

**Alternatives.**
1. Allocate freight/tax — requires an approved allocation rule the owner has not given.
2. Convert currencies — requires an exchange-rate source and a rate-date policy.
3. Assume everything is GHS silently — hides a real data problem.

**Operational consequences.** The estimate is honest about what it includes. A GHS-only restaurant
sees no difference today.

**Inventory and financial consequences.** No exchange gain/loss, no tax accounting, no cost
capitalisation.

**Recommended default.** Single currency per snapshot, no allocation, comparison only when currencies
match.

**Blocks.** P22.6.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R10 — Recipe costing updates

**Existing implementation.** Phase 21 freezes snapshots at the moment of an operational event
(production job snapshot, stock-count snapshot) and never rewrites them.

**Proposed behaviour.**
- Approving a version writes an immutable **cost snapshot** for that version.
- The recipe detail shows the **current estimate** (recomputed from today's purchase costs, on request
  with `recipes.calculate_costs`) alongside the **approved snapshot** of the current version.
- Nothing recalculates automatically on a price change; no background job rewrites a stored snapshot.

**Alternatives.**
1. Automatic recalculation on every goods receipt — silent historical drift and a write amplification on
   every receipt.
2. Only ever the snapshot — a user cannot see what the recipe costs today.

**Operational consequences.** A manager can compare "cost when approved" with "cost today" and decide
whether to re-price.

**Inventory and financial consequences.** No stored cost figure changes without an explicit,
audited action.

**Recommended default.** Snapshot on approval + explicit recalculation.

**Blocks.** P22.6.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R11 — Confirmed order requirements

**Existing implementation.** `Services/Procurement/DemandPlanningService.php` already defines the
authoritative demand windows and explicitly excludes quotations, unconfirmed orders, cancelled orders
and unapproved production jobs. Its payload states ingredient demand is unavailable until Phase 22.

**Proposed behaviour.** Ingredient requirements are calculated **only** from:
- orders in `confirmed | preparing | ready | out_for_delivery`;
- production jobs in `accepted | preparing | preparation_completed | quality_check |
  ready_for_packaging | packaged | ready_for_collection | ready_for_dispatch`;

reusing those exact constants. Quotations, `pending` orders, cancelled orders and `queued` jobs are
excluded and the exclusion is shown in the run output. A requirement calculation **never** posts a
stock movement.

**Alternatives.**
1. Include `pending` orders — the brief explicitly forbids treating unconfirmed requests as demand.
2. Define a second status list in the recipe module — two sources of truth that will diverge.

**Operational consequences.** The kitchen plans against accepted work only.

**Inventory and financial consequences.** No reservation and no deduction: demand is a read-only
projection over the existing ledger.

**Recommended default.** Reuse the existing constants verbatim.

**Blocks.** P22.4.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R12 — Production ingredient consumption

**Existing implementation.** Stock leaves the ledger only through `StockLedgerService::post()` with a
movement type, a reason, an actor, an optional source reference and an idempotency key. `manual_issue`
exists. Nothing deducts stock automatically — not even a completed production job.

**Proposed behaviour.** **Manual issue by an authorised production user.** A user holding
`production_ingredients.issue` selects a production job, a recipe version, a stock item, a quantity, a
unit, a stock location and (where the item is batch tracked) a batch; the service validates against the
planned requirement, posts a `manual_issue` movement with
`source_type = production_job`, `source_id`, `source_reference`, then stores the issue row with the
movement id and the idempotency key. Nothing is deducted automatically at any status change.

**Alternatives.**
1. Calculated and proposed for confirmation — a second "suggested issue" object to reconcile; can be
   layered on later.
2. Automatic deduction on production completion — explicitly forbidden by the brief without approval.
3. Record only after completion — loses the moment stock actually leaves the store.

**Operational consequences.** The store issues what it hands over, which is the only quantity anyone can
evidence. A job can be planned without any issue being recorded; the shortfall is visible in the issue
report rather than silently deducted.

**Inventory and financial consequences.** Every reduction is an auditable ledger movement with an actor
and a reason. No new movement type is invented — `manual_issue` already exists in the ledger's
`DIRECTIONS` map.

**Recommended default.** Manual issue through the existing ledger, gated on its own permission.

**Blocks.** P22.7 only. Everything else in Phase 22 proceeds without it.

**Owner decision:** ☐ approved as recommended ☐ not approved (skip P22.7) ☐ alternative: ______________

---

## R13 — Partial production

**Existing implementation.** Production jobs have a status ladder but no partial-completion quantity;
`production_job_items` hold integer quantities.

**Proposed behaviour.** Requirements scale by the quantity actually being produced in that operation:
each issue states the quantity it covers. An issue is recorded against the job with its own idempotency
key, so a repeated submission returns the original issue instead of a second movement. Uncompleted
quantity is never consumed. A correction is a new adjustment movement under the existing rules — no new
reversal architecture.

**Alternatives.**
1. Issue the whole job's requirement at start — consumes stock that may never be produced.
2. Track a per-job "consumed percentage" — an invented metric with no ledger basis.

**Operational consequences.** A half-completed job consumes half the ingredients, evidenced by the
issues recorded.

**Inventory and financial consequences.** Stock cannot go negative (the ledger enforces it) and cannot be
consumed twice (the idempotency key enforces it).

**Recommended default.** Per-operation issue quantities with idempotency; no automatic completion-time
consumption.

**Blocks.** P22.7.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R14 — Substitutions

**Existing implementation.** No substitution concept exists in inventory or production.

**Proposed behaviour.** **Defer substitutions from Phase 22.** A recipe ingredient carries a free-text
preparation/substitution note, but the system records no substitution, no equivalence and no cost
effect. Anything actually used in place of an ingredient is a stock issue of the item really used.

**Alternatives.**
1. Equivalent-stock-item substitutions with conversion — needs an equivalence model, an authorisation
   rule and food-safety review.
2. Free substitution of any active stock item — the brief forbids arbitrary substitution bypassing
   inventory and food-safety rules.

**Operational consequences.** Staff who substitute record what they really used; the planned requirement
and the actual issue can differ and the report shows both.

**Inventory and financial consequences.** No hidden cost change: the cost follows the item issued.

**Recommended default.** Defer.

**Blocks.** Nothing.

**Owner decision:** ☐ defer as recommended ☐ approved with these rules: ______________________

---

## R15 — Allergen and dietary information

**Existing implementation.** `ProductionJobDietaryWarning` already freezes `restriction_type`,
`allergen`, `severity`, `ingredients_to_avoid` and `preparation_instructions` per production line;
school dietary requirements and change logs exist; customer allergy notes arrive as order-item
instructions. No recipe-level vocabulary exists.

**Proposed behaviour.** A recipe version carries:
- `contains_allergens` — a controlled list (the 14 recognised allergen groups) with an explicit
  **`allergens_verified` boolean**, default `false`;
- `dietary_tags` — a controlled list (vegetarian, vegan, gluten-free, halal, …), each an explicit claim
  by the author;
- `is_vegetarian` / `is_vegan` tri-state (`unknown | yes | no`), default `unknown`;
- free-text cross-contamination and handling notes, **internal only**.

The API and UI render an unverified recipe as **"allergen information not verified"** and never as
"allergen-free". An empty list with `allergens_verified = false` is never presented as "contains none".
Public menu endpoints are untouched: no recipe allergen or kitchen note is exposed publicly in Phase 22.

**Alternatives.**
1. Treat an empty allergen list as "free from" — the exact claim the brief forbids.
2. Derive allergens from ingredient categories automatically — invents claims from unrelated data.

**Operational consequences.** Someone must verify a recipe before its allergen statement can be relied
on; until then the interface says so.

**Inventory and financial consequences.** None.

**Recommended default.** Controlled vocabulary + explicit verification state + internal-only notes.

**Blocks.** Schema (P22.3) and the food-safety tests.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R16 — Recipe cost and menu pricing

**Existing implementation.** `menu_items.price` (`decimal(10,2)`) is the only selling price and is
edited only by the menu administration screens.

**Proposed behaviour.** For a version with complete, verified costs and a linked menu item:
batch ingredient cost, cost per portion, menu price, estimated gross margin amount, estimated gross
margin percentage and food-cost percentage — all labelled **"estimated"**. Missing inputs produce
"cost unavailable", never zero. Phase 22 contains **no write path to `menu_items.price`**.

**Alternatives.**
1. Suggested price based on a target food-cost percentage — a pricing policy the owner has not approved.
2. Hide margins entirely — removes the main management value of costing.

**Operational consequences.** A manager can see a dish's ingredient margin; re-pricing stays a deliberate
menu action.

**Inventory and financial consequences.** Margin is an ingredient estimate, not net profit: no labour,
rent, utilities or tax is included, and the labels say so.

**Recommended default.** Show all five figures when inputs are complete; never write a menu price.

**Blocks.** P22.6.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R17 — Recipe deletion and archival

**Existing implementation.** Phase 21 never deletes an operational record: suppliers and locations are
deactivated, purchase orders cancelled and replaced, stock movements immutable. Foreign keys use
`restrictOnDelete` on the ledger.

**Proposed behaviour.** A recipe is **archived**, never deleted. Versions are never deleted. A version
referenced by a requirement run, a production issue or a cost snapshot cannot be archived either — only
the recipe as a whole, which keeps every historical reference resolvable. Archived recipes are excluded
from selection for new requirement calculations but remain readable in history and reports.

**Alternatives.**
1. Soft delete — hides the row from default queries and risks a historical reference reading as missing.
2. Hard delete with cascade — destroys traceability.

**Operational consequences.** The register keeps a complete history; a discontinued dish stays auditable.

**Inventory and financial consequences.** Historical requirements and issues keep a resolvable recipe.

**Recommended default.** Archive only, `restrictOnDelete` on every reference.

**Blocks.** Schema.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## R18 — Stock shortage handling

**Existing implementation.** Phase 21 exposes low stock against a configured minimum and a read-only
demand view. It never creates a requisition, transfers stock or reserves it.

**Proposed behaviour.** A requirement run reports, per stock item and **per location**: required
quantity, available quantity, shortage quantity, the applicable minimum threshold and the source lines.
Shortages are information. No requisition, purchase order, transfer or reservation is created, and no
production job is blocked by the system — a human decides.

**Alternatives.**
1. Auto-create a requisition from a shortage — explicitly excluded without approval.
2. Block production when stock is short — the system would halt work on an estimate, not a fact.
3. Treat all locations as one pool — the brief forbids it.

**Operational consequences.** A planner sees exactly where the gap is and acts on it.

**Inventory and financial consequences.** No stock moves because a requirement was calculated.

**Recommended default.** Report only, per location, no automatic action.

**Blocks.** P22.5.

**Owner decision:** ☐ approved as recommended ☐ alternative: ______________________

---

## Decisions that do not block the phase

- **R7** (preparation loss) and **R14** (substitutions) are deferred capabilities. The phase is complete
  without them; requirement totals are "as issued".
- **R12** is scoped to P22.7 alone. If it is not approved, P22.1–P22.6, P22.8 and P22.9 are unaffected
  and the phase is reported as complete **without** production issuing.

## What has been implemented so far

Nothing. P22.0 (baseline) is complete; P22.1 produced this register and the design document. No
migration, model, route, screen or test for Phase 22 exists yet, and `special_delicacies_db` has not
been touched.
