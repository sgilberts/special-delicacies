# Restaurant branding

The restaurant's name is the `restaurant_name` row in `restaurant_settings`, read through `App\Services\RestaurantBranding`. Nothing else stores a copy. `Special Delicacies` remains only as the fallback for a missing or blank name, or an unreachable database or API.

| Channel | When the name is read |
| --- | --- |
| Website, customer and staff screens | From `/content`; open sessions re-read it on the `restaurant.branding` broadcast |
| Email subject, body and sender name | When the email is sent. A queue worker re-reads the settings before each job, so mail queued before a rename goes out under the new name |
| SMS body | When the SMS is sent |
| Authenticator issuer, passkey name | At enrolment, unless `TWO_FACTOR_ISSUER` or `WEBAUTHN_RP_NAME` is set. Entries already saved on a person's device keep the old name |

## What a rename does not change

- **SMS sender ID.** The Arkesel and Hubtel adapters send the sender ID saved in Communication Settings. A rename does not alter it: register the new ID with the provider, then update the setting.
- **A custom email sender name.** A name typed in Communication Settings that differs from the restaurant's name is a deliberate override and stays.
- **Link previews.** Crawlers that do not run JavaScript see the neutral title and description in `index.html`.
