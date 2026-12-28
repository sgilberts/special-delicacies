# Profile updates

## Causes found

1. **Customer and CRM lists were always empty.** The API returns `data: [...]`; both pages read `data.data`.
2. **Staff could not save their profile.** The page sent `PATCH /auth/profile`; only `POST` exists. The error was not shown.
3. **The staff list was cached for 10 seconds** in the browser, so a change made elsewhere did not appear.
4. **A failed customer save showed nothing.**
5. **Clearing a staff phone number, or an administrator changing staff contact details, kept the old "verified" mark.**

## Behaviour now

- `PATCH /api/v1/customer/profile` and `POST /api/v1/auth/profile` save, then return the stored record. The form shows what was stored.
- Customer, CRM and staff lists read the database on every load. The customer list also has paging, loading, empty and error states.
- Changing an email address or phone number clears its verification. Reformatting the same number does not.
- Only name, email, phone and (staff) password and photo can change. Role, permissions, account status and verification dates are ignored if sent.

## Realtime

`ProfileRecordUpdated` is sent on the private channels `profiles.customers` (needs `customers.view`) and `profiles.staff` (needs `staff.view`). It carries the record id only; the page re-reads the record through its own API. Without Reverb the pages refresh when opened and when their tab becomes visible again. A staff correction also refreshes the customer's own open pages.

## Tests

`ProfileSynchronisationTest`, `tests/profile-and-marketing.test.mjs`.

## Limits

- Live delivery through a running Reverb server was not tested; the event, its content and its channel permissions were.
- Two people editing the same record: the last save wins, as before.
