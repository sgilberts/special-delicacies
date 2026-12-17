# Login Devices, Session Management and Security Intelligence — API Reference

All endpoints live under `/api/v1`. Authenticated endpoints expect a Sanctum bearer token
(`Authorization: Bearer <token>`). Responses use the application envelope:

```json
{ "success": true, "data": { } }
```

| Status | Meaning |
| --- | --- |
| 401 | No, expired or revoked session |
| 403 | Missing permission, or a staff account that has not completed authenticator enrollment |
| 404 | The record does not exist **for this account** (another account's id never resolves) |
| 422 | Validation failure, already-ended session, or an invalid/expired confirmation link |
| 429 | Throttled |

Two notes that apply everywhere:

- **Raw IP addresses are masked** for every ordinary viewer, including the account holder. Only a caller holding
  `security.login_activity.view_sensitive` receives the raw address, and the response says so via
  `can_view_sensitive`.
- **Second-factor re-authentication.** Blocking, unblocking and "sign out everywhere" require the request body to
  carry the account `password` and, when a second factor is enabled, a current `code` (authenticator or recovery
  code). A request without them is refused with `422` and field errors.

## 1. Customer self-service — `/security/*`

Authenticated customer token. Every record is scoped to the signed-in customer.

| Method | Path | Body / query | Returns |
| --- | --- | --- | --- |
| GET | `/security/devices` | — | `devices[]`, `summary` (`total_devices`, `recognized_devices`, `active_sessions`, `blocked_devices`, `open_alerts`, `pending_confirmations`, `current_device_id`, `last_login_at`), `geolocation` (`configured`, `notice`) |
| GET | `/security/devices/{device}` | — | Device detail with its recent `events` and `alerts` |
| PATCH | `/security/devices/{device}` | `label` (nullable, ≤60) | Saved label |
| POST | `/security/devices/{device}/block` | `password`, `code`, `reason` (optional) | `blocked: true`, `revoked_sessions` |
| POST | `/security/devices/{device}/unblock` | `password`, `code`, `reason` (optional) | `blocked: false` (`422` when not blocked) |
| GET | `/security/sessions` | — | `sessions[]`, `current_session_id` |
| DELETE | `/security/sessions/{session}` | — | `signed_out_current`; `422` when already ended |
| POST | `/security/sessions/revoke-others` | — | `revoked` count; the caller's own token is kept |
| POST | `/security/sessions/revoke-all` | `password`, `code` | `revoked`, `signed_out_current: true` |
| GET | `/security/login-events` | `result` (`success`/`failure`), `device_id`, `country` (ISO-2), `method`, `suspicious` (bool), `from`, `to`, `page`, `per_page` | Paginated `events[]` |
| GET | `/security/login-events/{event}` | — | One event |
| GET | `/security/alerts` | `status` (`open`/`acknowledged`/`reviewed`), `type`, `risk_level` | Paginated `alerts[]` |
| POST | `/security/alerts/{alert}/acknowledge` | — | Alert marked acknowledged |

Throttles: device update 30/min, block and unblock 10/min, session revocation 30/min, revoke-others and
revoke-all 10/min, alert acknowledgement 60/min.

## 2. Staff self-service — `/auth/security/*`

The same resources for the signed-in staff member, at the staff prefix. These endpoints stay reachable before
authenticator enrollment (a staff member can always review their own sign-ins).

| Method | Path |
| --- | --- |
| GET | `/auth/security/devices`, `/auth/security/devices/{device}` |
| PATCH | `/auth/security/devices/{device}` |
| POST | `/auth/security/devices/{device}/block`, `/auth/security/devices/{device}/unblock` |
| GET | `/auth/security/sessions` |
| DELETE | `/auth/security/sessions/{session}` |
| POST | `/auth/security/sessions/revoke-others`, `/auth/security/sessions/revoke-all` |
| GET | `/auth/security/login-events`, `/auth/security/login-events/{event}` |
| GET | `/auth/security/alerts` |
| POST | `/auth/security/alerts/{alert}/acknowledge` |

## 3. Public confirmation — `/security/confirmations/*`

No authentication. The single-use token is validated on the backend and never grants a session.

| Method | Path | Body / query | Returns |
| --- | --- | --- | --- |
| GET | `/security/confirmations/{publicId}` | `token` (query) | Masked `account` (name, masked email), `event` (device, OS, browser, location, risk level, confirmation status, session status), `expires_at`, `action`, `used`, `notice` |
| POST | `/security/confirmations/{publicId}` | `token`, `action` = `confirm` \| `report` | `status` (`confirmed`/`reported`), and `session_revoked` when reported |

An invalid, used or expired token returns `422` with a `token` field error. Throttles: 30/min for reads, 10/min
for actions.

## 4. Administrative monitoring — `/admin/security/*`

Staff token **and** the listed permission. Ordinary administrators hold none of these by default.

| Method | Path | Permission | Query / body |
| --- | --- | --- | --- |
| GET | `/admin/security/login-activity` | `security.login_activity.view` | `result`, `risk_level`, `country`, `q`, `page`, `per_page` |
| GET | `/admin/security/login-activity/{event}` | `security.login_activity.view` | — |
| GET | `/admin/security/sessions` | `security.active_sessions.view` | `q`, `page`, `per_page` |
| DELETE | `/admin/security/sessions/{session}` | `security.sessions.revoke` | — (throttle 30/min) |
| GET | `/admin/security/devices` | `security.devices.view` | `q`, `page`, `per_page` |
| GET | `/admin/security/devices/{device}` | `security.devices.view` | — |
| GET | `/admin/security/alerts` | `security.alerts.view` | `status`, `type`, `risk_level`, `page`, `per_page` |
| POST | `/admin/security/alerts/{alert}/review` | `security.alerts.manage` | `status` = `acknowledged` \| `reviewed`, `notes` (≤2000) |
| GET | `/admin/security/blocked-devices` | `security.devices.view` | `page`, `per_page` |

Every row carries an `account` reference (`type`, `id`, `name`, `email`) so one queue serves customers and staff.
List responses include `can_view_sensitive`, and the alert list also returns `summary` (`open`, `reviewed`).

Example — `GET /admin/security/alerts?status=open`:

```json
{
  "success": true,
  "data": {
    "alerts": [
      {
        "id": 12,
        "type": "impossible_travel",
        "risk_level": "high",
        "title": "Sign-in from an unexpected location",
        "status": "open",
        "account": { "type": "customer", "id": 42, "name": "Ama Mensah", "email": "ama@example.com" },
        "event_occurred_at": "2026-12-17T06:12:00+00:00",
        "risk_reasons": ["New country", "Impossible travel"],
        "ip_address": "102.***.***.14"
      }
    ],
    "summary": { "open": 1, "reviewed": 0 }
  },
  "meta": { "current_page": 1, "last_page": 1, "per_page": 25, "total": 1 }
}
```

## 5. Error examples

| Case | Response |
| --- | --- |
| Another account's device id | `404` — the record does not exist for this account |
| Blocking without re-authentication | `422` `{"errors":{"password":["The password you entered is incorrect."]}}` |
| Second factor required but no code | `422` `{"errors":{"code":["Enter the current code from your authenticator app."]}}` |
| Revoking an ended session | `422` `{"success":false,"message":"That session has already ended."}` |
| Admin endpoint without the permission | `403` `{"success":false,"message":"Forbidden. You do not have permission to perform this action."}` |
| Unenrolled staff account on the console | `403` `{"code":"two_factor_enrollment_required"}` |
| Reused or expired confirmation link | `422` `{"errors":{"token":["This confirmation link is invalid, already used or has expired. Open your login devices to review the sign-in instead."]}}` |

## 6. Data retention command

`php artisan security:prune-login-data` applies the retention policy (login events, raw IP text, confirmation
tokens). It is safe to schedule daily; events referenced by an open or acknowledged alert are kept.
