# Seating-Area Images and Reservation Calendar — Fix Report

**Branch:** `fix-reservation-display`
**Base commit at start:** `ec9605f` (Merge pull request #59)
**Scope:** public reservation page only — table cards, seating-area images, date selection, live availability.
**Completion classification:** **CONDITIONALLY READY** (see §18).

---

## 1. Root cause of individual-table image rendering

`tableResources` in the public reservation page mapped the parent seating area's
`primary_image_url` into each table's `imageUrl`, so a table card rendered the area's
photograph as if it belonged to the table. When the area had no image the card rendered
nothing, but the "View details" dialog still opened with a large empty `LayoutGrid`
placeholder block — the blank image area customers reported. Individual tables have no
image column; the picture came entirely from that frontend mapping.

## 2. Files changed to remove table images

- `frontend/src/pages/public/ReservationsPage.tsx`
  - `tableResources` no longer sets `imageUrl`; the `areaImageById` lookup that fed it was
    removed (seating areas resolve their own image).
  - The details dialog renders a media block **only** for the seating-area tab, so a table
    dialog is a pure record: name, seating area, capacity, availability.

## 3. Root cause of missing seating-area images

Three separate causes, all addressed:

1. **Host mismatch:** the API returns `asset('storage/…')`, which follows the host the
   request arrived on. The SPA must resolve that path against the **API** origin
   (`VITE_API_BASE_URL`), not the page origin. That resolution lives in
   `frontend/src/lib/assetUrl.ts` and was introduced by commit `591649f`; this pass
   re-verified it end to end.
2. **Legacy doubled prefix:** rows stored as `public/storage/…` or `storage/app/public/…`
   produced `/storage/storage/…`, which 404s. The prefix is now collapsed in both the model
   accessor and the frontend resolver.
3. **No fallback:** a missing or failing image left an empty box or a broken-image icon;
   both are now replaced by a labelled fallback tile.

## 4. Storage paths and media routes inspected

| Layer | Location / value |
| --- | --- |
| Disk | `public` → `storage_path('app/public')` |
| Upload | `storeAs('seating-areas', $filename, 'public')` in `SeatingAreaController::storeImages` |
| Validation | `images.*`: `file`, `image`, `mimes:jpg,jpeg,png,webp`, `max:5120`, max 8 files |
| Database | `seating_area_images.path` stores the disk-relative path, e.g. `seating-areas/<40 chars>.png` |
| URL | `SeatingAreaImage::getUrlAttribute()` → `asset('storage/'.$path)` |
| Symlink | `public/storage` → `storage/app/public` (`php artisan storage:link` in the container setup) |
| Serving | nginx `location /storage/ { proxy_pass http://api:8000; }` — same origin as the SPA |
| API | `GET /api/v1/reservations/config` → `areas[].images[].url`, `areas[].primary_image_url` |
| Frontend | `assetUrl()` rewrites any `/storage/…` path onto the API origin |

## 5. Corrected image URL resolution

- `SeatingAreaImage::getUrlAttribute()` trims the stored value, returns absolute URLs
  untouched, strips a legacy `public/storage/` or `storage/app/public/` prefix, then builds
  `asset('storage/…')` — one `/storage/` segment, never two.
- `assetUrl()` collapses a duplicated storage prefix, then resolves the path against the API
  origin from `VITE_API_BASE_URL`. No host is hard-coded; nothing becomes publicly readable
  that was not already served by the existing `/storage/` route.
- `SelectionGrid` and the details dialog hide an image that fails to load and show the
  fallback instead of a broken icon.

## 6. Browser evidence of seating-area images rendering

Against the running preview stack (`http://localhost:3000` → nginx → api/web):

- Direct request `GET /storage/seating-areas/dNW5…png` → **200**, `image/png`, 157 bytes.
- Rendered card: `src="https://3000-…/storage/seating-areas/dNW5….png"`, `complete: true`,
  **`naturalWidth: 64`** (a broken image reports 0).
- Desktop and mobile captures show the uploaded image on the seating-area card and the
  "Photo coming soon" tile on the area that has no image.

## 7. Calendar reload root cause

No full-page reload exists in the current source: there is no `window.location.reload`,
no `location.assign`, no native form submission from the calendar, and every calendar
control is a `type="button"`. Date selection only sets React state (`date` / `venueDate`).

Measured in the live page: after clicking two calendar dates, `performance.timeOrigin` was
unchanged, `performance.getEntriesByType('navigation').length === 1`, and the path stayed
`/reservations`. Date selection is an in-page state change.

## 8. Changes made to date selection and React state

- **Request-identity guards** (`useRef` counters) on `loadVenueDay` and `loadVenueCalendar`:
  a slower response for an earlier date can no longer overwrite the date the customer is
  looking at, and the inline loader only clears for the newest request.
- The table/seating availability read keeps its existing `AbortController`, so a rapid date
  change cancels the previous request.
- A date change never resets unrelated inputs (party size, duration, contact details).

## 9. Availability APIs used

- `GET /api/v1/reservations/config` — areas (with images), tables, venue settings, policy.
- `GET /api/v1/reservations/availability?date&start_time&end_time&party_size&reservation_category`
  — per-table and per-area availability, computed server-side.
- `GET /api/v1/reservations/venue-calendar?from&to` — per-date status for the month grid.
- `GET /api/v1/reservations/venue-day?date` — occupied and available whole-venue periods.
- `POST /api/v1/reservations` — submission; the backend revalidates capacity and conflicts.

## 10. Date-specific availability behaviour

Selecting a date re-reads the backend for that date and replaces the table/area list and the
whole-venue period table in place. Verified live: a table with a confirmed booking for
2026-12-05 showed "Unavailable for this time" at 19:00 and became available again after
switching the date to 2026-12-07 — with availability requests issued for both dates and no
document reload.

## 11. Real-time event / refresh mechanism

- New public event `App\Events\PublicReservationAvailabilityChanged`
  (`ShouldBroadcast`, `ShouldDispatchAfterCommit`) on channel `reservations.availability`,
  broadcast as `availability.changed` with the payload `{ date }` — the service date only,
  never customer data.
- Dispatched from `ReservationService::recordEvent()`, so every status transition that can
  free or consume capacity (submitted, approved, confirmed, declined, cancelled, completed,
  expired) signals listeners. The API remains the authoritative source of availability.
- `useReservationAvailabilityChannel()` subscribes the public page through the existing Echo
  client (Reverb). A matching date refreshes the current tab's availability; a reconnect
  re-reads the current selection once; the subscription is created once and left on unmount.
- No second real-time service was introduced.

## 12. Results per reservation type

| Type | Result |
| --- | --- |
| Table reservation | Tables render as records with no image (verified in the browser); capacity, area and availability shown; unavailable tables cannot be selected; multi-table selection and combined capacity unchanged. |
| Seating-area booking | Uploaded area image renders; missing image shows a labelled fallback; multi-area selection and backend capacity validation unchanged (backend tests pass). |
| Whole-venue booking | Calendar and occupied/available periods work and update on date change; capacity stays configuration-driven (backend tests cover capacity and booking restrictions). The preview database has no configured venue capacity, so an end-to-end whole-venue submission was not exercised in the browser. |

## 13. Backend test results

- `vendor/bin/phpunit` (full suite, `memory_limit=1G`): **1255 tests, 7641 assertions, 8 skipped, OK**.
- Reservation-focused suites (`--filter=Reservation`): **75 passed, 6 skipped**.
- New tests in `backend/tests/Feature/ReservationMultiAreaAndVenueTest.php`:
  - `test_a_legacy_storage_prefix_is_collapsed_into_one_storage_segment` — `public/storage/…`
    never produces `/storage/storage/…`.
  - `test_booking_and_cancelling_announce_the_affected_availability_date` — the public event
    fires with the service date on create and on cancel.
- Note: the container's default PHP `memory_limit` (128M) is too low for the full suite; run
  it with `php -d memory_limit=1G vendor/bin/phpunit`.

## 14. Frontend test results

- `npx tsc -b` — clean.
- `npx oxlint` on the changed files — 0 errors (only the repository's existing
  `set-state-in-effect` warnings).
- `npm run build` — succeeds, postbuild SPA fallback written.
- `npm run test:*` (rbac, customers, notifications, reports, culinary, realtime, prefetch) —
  all exit 0, 75 assertions.

## 15. Browser acceptance results

| Scenario | Result |
| --- | --- |
| 1 — Table display | **Pass.** No `<img>` anywhere inside the booking form on the table tab; the card shows name, area, capacity and availability; the details dialog has zero images and no photo fallback. |
| 2 — Seating-area images | **Pass.** Uploaded image loads (naturalWidth 64, HTTP 200); an area without an image shows "Photo coming soon"; verified at mobile and desktop widths. |
| 3 — Calendar selection | **Pass.** Two dates selected in sequence; the selected day changed, availability and venue-day data refreshed, and the document did not reload. |
| 4 — Real-time availability | **Partially verified.** With the page open on a date, a booking created through the public API flipped the open page to "Unavailable for this time" with no reload (event → refetch). The cancellation broadcast was confirmed at event/queue level after an admin cancel, but the page reaction to a *cancel* was not captured in the browser because the public cancel endpoint rate-limited the script. |

## 16. Desktop and mobile results

- Mobile 675px: table tab image-free; seating-area cards stack with image or fallback;
  calendar usable.
- Desktop: seating-area grid shows the uploaded image; table cards remain image-free.
- No horizontal overflow or broken layout observed in the captures.

## 17. Git status

- Branch `fix-reservation-display`; no rebase, reset, merge or deployment.
- Modified: `backend/app/Models/SeatingAreaImage.php`,
  `backend/app/Services/ReservationService.php`,
  `backend/tests/Feature/ReservationMultiAreaAndVenueTest.php`,
  `frontend/src/components/public/reservation/SelectionGrid.tsx`,
  `frontend/src/lib/assetUrl.ts`, `frontend/src/pages/public/ReservationsPage.tsx`.
- Added: `backend/app/Events/PublicReservationAvailabilityChanged.php`,
  `frontend/src/hooks/useReservationAvailabilityChannel.ts`, this report.
- No protected database (`special_delicacies_db`, `erm_db`) was touched; all runtime testing
  used the isolated preview database. Every record created for verification (seating areas, a
  table, reservations) was removed, and the test image file was deleted with its area.

## 18. Known limitations and conclusion

Known limitations:

1. The live cancellation refresh was not demonstrated in the browser (public cancel endpoint
   rate-limited the script); the cancel path dispatches the same event, confirmed in the
   queue log.
2. Whole-venue submission could not be exercised in the browser because the preview database
   has no configured venue capacity; backend tests cover the capacity rules.
3. `npm run verify:spa` needs a built static server on port 4173 and is not meaningful against
   the Vite dev server.
4. The preview database has no seating areas of its own, so the page shows empty states until
   the owner adds areas in the admin screen.

**CONDITIONALLY READY** — the image, calendar and availability behaviour is fixed and
verified in the running application; the two items above (live cancellation refresh in the
browser, whole-venue submission with a configured capacity) remain for owner acceptance.
