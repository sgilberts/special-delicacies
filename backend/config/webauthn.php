<?php

/**
 * FIDO2 / WebAuthn passkey authentication.
 *
 * A WebAuthn ceremony is bound to one relying-party ID and to the exact
 * origin(s) the browser reports in its client data. Both are configured here
 * and verified on the server; a wildcard is never accepted.
 *
 * Local development (ServBay, or the container preview) is served from the
 * application URL, so the defaults derive from APP_URL / FRONTEND_URL. Set the
 * explicit variables when the public origin differs from the API origin.
 */

$originHost = static function (string $url): ?string {
    $host = parse_url($url, PHP_URL_HOST);

    return is_string($host) && $host !== '' ? $host : null;
};

$appUrl = rtrim((string) env('APP_URL', 'http://localhost'), '/');
$frontendUrl = rtrim((string) env('FRONTEND_URL', $appUrl), '/');

$allowedOrigins = array_values(array_unique(array_filter(array_map(
    static fn ($origin): string => rtrim(trim((string) $origin), '/'),
    explode(',', (string) env('WEBAUTHN_ALLOWED_ORIGINS', $appUrl.','.$frontendUrl)),
))));

$allowedHosts = array_values(array_filter(array_map($originHost, $allowedOrigins)));
$hostMatchesRpId = static function (string $host, string $rpId): bool {
    $host = strtolower($host);
    $rpId = strtolower($rpId);

    return $host === $rpId || str_ends_with($host, '.'.$rpId);
};

$defaultRpId = (string) ($originHost($frontendUrl) ?: $originHost($appUrl));
$configuredRpId = trim((string) env('WEBAUTHN_RP_ID', ''));
$rpIdMatchesAllowedOrigin = $configuredRpId !== ''
    && ($allowedHosts === [] || count(array_filter($allowedHosts, static fn (string $host): bool => $hostMatchesRpId($host, $configuredRpId))) > 0);
$rpId = $rpIdMatchesAllowedOrigin ? $configuredRpId : $defaultRpId;

return [

    /*
    |--------------------------------------------------------------------------
    | Relying party
    |--------------------------------------------------------------------------
    |
    | The relying-party ID is the effective domain of the application. It must
    | be a registrable suffix of every allowed origin, and it is hashed into
    | the authenticator data the server validates.
    |
    */

    // The ceremony runs in the browser on the frontend origin, so the default
    // relying party is that origin's host. An explicit WEBAUTHN_RP_ID wins
    // whenever it matches at least one allowed origin; otherwise fall back to
    // the frontend host so a stale local value cannot break production.
    'rp_id' => $rpId,
    'rp_name' => (string) env('WEBAUTHN_RP_NAME', env('APP_NAME', 'Special Delicacies')),

    /*
    |--------------------------------------------------------------------------
    | Allowed origins
    |--------------------------------------------------------------------------
    |
    | Every origin that may legitimately run a ceremony. Each value is compared
    | exactly against the origin in the signed client data; subdomains are not
    | implied.
    |
    */

    'allowed_origins' => $allowedOrigins,

    /*
    |--------------------------------------------------------------------------
    | Challenges
    |--------------------------------------------------------------------------
    |
    | Challenges are 32 bytes of cryptographic randomness, stored server-side,
    | short lived and single use. Only the ceremony options (including the
    | challenge) are persisted, never a credential or a biometric.
    |
    */

    'challenge_minutes' => (int) env('WEBAUTHN_CHALLENGE_MINUTES', 5),
    'max_attempts' => 5,
    'timeout_ms' => 60000,

    /*
    |--------------------------------------------------------------------------
    | Multi-factor policy
    |--------------------------------------------------------------------------
    |
    | A passkey with user verification is a strong, phishing-resistant factor.
    | The application nevertheless preserves the approved two-factor policy
    | until the owner explicitly opts in:
    |
    | - staff:    password + TOTP is the approved policy. A passkey signs the
    |             account in and, unless this flag is enabled, the existing TOTP
    |             step still follows.
    | - customer: two-factor authentication is opt-in. A customer who enrolled
    |             TOTP keeps that step after a passkey sign-in unless enabled.
    |
    | Set WEBAUTHN_STAFF_PASSKEY_SATISFIES_MFA / WEBAUTHN_CUSTOMER_PASSKEY_SATISFIES_MFA
    | to true to record the passkey's user verification as the approved second
    | factor for that audience.
    |
    */

    'staff_passkey_satisfies_mfa' => filter_var(env('WEBAUTHN_STAFF_PASSKEY_SATISFIES_MFA', false), FILTER_VALIDATE_BOOLEAN),
    'customer_passkey_satisfies_mfa' => filter_var(env('WEBAUTHN_CUSTOMER_PASSKEY_SATISFIES_MFA', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Credential management
    |--------------------------------------------------------------------------
    */

    'max_credentials_per_account' => (int) env('WEBAUTHN_MAX_CREDENTIALS_PER_ACCOUNT', 10),
    'default_label' => 'Passkey',

];
