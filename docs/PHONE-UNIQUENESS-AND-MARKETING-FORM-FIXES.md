# Phone numbers and marketing preferences

## One number, one account

The database compared numbers as text, so `0241234567` and `+233 24 123 4567` could belong to two accounts. `PhoneOwnership` compares what the number dials and holds a lock per number, so simultaneous attempts cannot both succeed.

| Situation | Response |
| --- | --- |
| New number | Accepted, not verified |
| Verified on another account | `422`, code `phone_already_verified` |
| On another account, not verified | `422`, ordinary "already taken" error |
| Own number, different format | Accepted, stays verified |

It applies to registration, customer and staff profile changes, and phone verification. Ownership is never transferred.

### Staff editing someone else's number

- The same check and per-number lock now cover customer and staff accounts created or edited by an administrator, and accounts claimed from a catering request. Nobody, including a Super Administrator, can assign a number another account of that type holds.
- Replacing a **verified** number needs the `security.phone_override` permission and a written reason. It is recorded as `customer.phone_override` or `staff.phone_override`. Only Super Administrators have it by default.
- The new number starts unverified, and a code sent to the old number cannot verify it.

The verified response names no account. In registration it is given only when everything else in the form is valid, and that endpoint allows five attempts a minute. There is no separate lookup.

`PhoneTakenDialog` shows the message. The form keeps what was typed. "Sign in instead" is offered only during registration.

The lock uses the application cache. With more than one server, the cache must be shared (the default `database` store is).

## Marketing checkboxes

**Cause.** The page started with both boxes ticked, then read `email_opt_in` and `sms_opt_in`, which the API does not return, so both flipped to unticked. Saving sent the same wrong names, which the API ignored while the page said "saved". Choices were never stored.

**Fix.** The page reads `channels.<name>.consented` and sends `email` / `sms`. Until the saved choices arrive it shows a same-size placeholder instead of a guess. No timers or CSS workarounds.

Only email marketing is enabled in `config/marketing.php`, so the SMS box is shown disabled with "Not offered by the restaurant yet."

Customers who used this page before have no stored choice and must choose again.

## Tests

`PhoneOwnershipTest`, `tests/profile-and-marketing.test.mjs`. On MySQL, four simultaneous registrations of one number in four formats produced one account.

## Limits

Accounts that already share a number in different formats are not changed. The first to verify keeps it.
