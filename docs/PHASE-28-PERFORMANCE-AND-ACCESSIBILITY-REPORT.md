# PHASE 28 — PERFORMANCE AND ACCESSIBILITY REPORT

**Phase:** 28 — Full-system integration, end-to-end QA and release-readiness validation
**Date:** 2026-12-01
**Environment:** Laravel 13 on PHP 8.4.28 (`php artisan serve`, single process), MySQL 8.4.13,
React 19 on the Vite dev server — the sandbox preview stack, not a production deployment.

---

## 1. Method

Timings were taken with `curl -w '%{http_code} %{time_starttransfer} %{time_total}
%{size_download}'` against the running API, authenticated with a super-admin token, on the current
dataset. `time_starttransfer` is the time to first byte (server processing); `time_total` includes
transfer.

**Dataset caveat.** The database holds a small demonstration dataset (a handful of customers,
orders, menu items and no invoices). These figures demonstrate the absence of pathological queries
and gross regressions; they are **not** throughput measurements at production scale.

## 2. Measurements

| Endpoint | TTFB (s) | Total (s) | Body (B) | Status |
|---|---|---|---|---|
| `/admin/customers` | 0.0315 | 0.0320 | 148 | 200 |
| `/admin/orders` | 0.0259 | 0.0263 | 90 | 200 |
| `/admin/intelligence/dashboard` | 0.1281 | 0.1286 | 4,008 | 200 |
| `/admin/intelligence/menu-planning` | 0.0320 | 0.0325 | 1,032 | 200 |
| `/admin/financials/reports` | 0.0275 | 0.0280 | 238 | 200 |
| `/admin/inventory/reports/stock-on-hand` | 0.0305 | 0.0310 | 90 | 200 |
| `/admin/kitchen/dashboard` | 0.0381 | 0.0386 | 787 | 200 |
| `/admin/delivery/board` | 0.0359 | 0.0363 | 257 | 200 |

Every endpoint answered in under 130 ms. The intelligence dashboard is the slowest because it
aggregates several read-only services in one request; the menu-planning insight, which previously
crashed (D-28-01), answers in 32 ms after the fix.

The wider 17-endpoint table recorded earlier in the phase is in
`PHASE-28-INTEGRATION-TEST-EVIDENCE.md` §M and shows the same shape (all under 115 ms at the time).

## 3. Frontend build weight

`vite build` output from this pass: largest chunks `index` 984.78 kB (192.93 kB gzip), `schemas`
260.87 kB (58.30 kB gzip), `axios` 147.60 kB (39.88 kB gzip). Build time 1.00 s. Admin routes are
lazy-loaded by the router, so a public visitor does not download the administration bundle.

**Observation, not a defect:** the main chunk is large for a public site; further route-level
splitting of the public pages would be a follow-up optimisation, not a Phase 28 requirement.

## 4. Accessibility review

This was a targeted source + computed-style review of the surfaces Phase 28 changed, not a full
audit.

### 4.1 Public navigation drawer (new)

| Property | Value | Evidence |
|---|---|---|
| Semantics | `role="dialog"`, `aria-modal="true"`, `aria-label="Site navigation"` | source |
| Close control | real `<button>` with `aria-label="Close navigation menu"`, 44×44 px target | source + computed box |
| Dismissal | Escape key, backdrop click, and any navigation | source + browser (close button exercised) |
| Focus | close button receives focus on open; focus restored to the trigger on close | source |
| Scroll lock | body scroll locked while open | source |
| Theme | dark: surface `rgb(41, 33, 28)` / ink `rgb(245, 238, 229)`; light: `rgb(255, 255, 255)` / `rgb(48, 32, 25)` | computed styles in both themes |
| Layout | no horizontal overflow at 675 px; drawer width `min(20rem, 85vw)` | computed overflow = 0 |

### 4.2 Admin account menu (new)

| Property | Value | Evidence |
|---|---|---|
| Trigger | `<button>` with `aria-haspopup="menu"`, `aria-expanded`, `aria-controls` | source + browser |
| Menu | `role="menu"`, `aria-label="Account"`; entries are `role="menuitem"` | browser (`My Profile`, `Restaurant Settings`, `Reverb Monitor`, `Log out`) |
| Dismissal | Escape, outside click, and selection | source |
| Focus | returns to the trigger on close | source |
| Target size | trigger ≥ 44 px tall | source |

### 4.3 Theme tokens

Both themes were checked on the new drawer with computed styles rather than by eye: the panel and
its ink use the theme tokens (`--color-surface`, `--color-text`), so dark mode is a dark panel with
cream ink and light mode a white panel with dark ink. No hardcoded light-only surface was found in
the new components.

### 4.4 Not verified

* A screen-reader pass (NVDA/JAWS/VoiceOver) — not available in this environment.
* An automated accessibility audit (axe-core, Lighthouse) — not installed; no score is claimed.
* Keyboard-only traversal of every page.
* Colour-contrast ratios computed to WCAG thresholds for every token pair; only the two theme
  surfaces above were inspected.
