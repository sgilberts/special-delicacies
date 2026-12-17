<?php

/**
 * Login devices, session management and security intelligence.
 *
 * Every threshold and provider in this file is a deliberate, documented policy
 * decision. Nothing here is a financial rule, and no value silently weakens the
 * approved authentication policy: device recognition is an additional risk
 * signal, never a substitute for a password, TOTP, passkey or recovery code.
 */

return [

    /*
    |--------------------------------------------------------------------------
    | Device recognition
    |--------------------------------------------------------------------------
    |
    | The recognition identifier is 32 random bytes stored in an HttpOnly cookie
    | and only ever persisted as a SHA-256 hash. It is account scoped: the same
    | browser has one device record per account it has signed in to. It is a
    | signal, not proof of identity.
    |
    */

    'device_cookie' => env('SECURITY_DEVICE_COOKIE', 'sd_device'),
    'device_cookie_days' => (int) env('SECURITY_DEVICE_COOKIE_DAYS', 365),
    'device_label_max' => 60,

    /*
    |--------------------------------------------------------------------------
    | Native application clients
    |--------------------------------------------------------------------------
    |
    | A User-Agent that merely mentions Android or iOS is never treated as a
    | native application. A client must present an approved identifier in the
    | X-Client-Id header; anything unknown is classified as a web browser.
    |
    | Example:
    | 'special-delicacies-android' => [
    |     'type' => 'android_app',
    |     'name' => 'Special Delicacies Android',
    |     'platform' => 'android',
    | ],
    |
    */

    'native_clients' => [],

    /*
    |--------------------------------------------------------------------------
    | Approximate IP geolocation
    |--------------------------------------------------------------------------
    |
    | Providers:
    | - none    (default) no lookup is performed; the interface states that the
    |           location is unavailable. No third party receives an IP address.
    | - local   a self-hosted JSON dataset of CIDR ranges; no network call.
    | - http    an explicitly configured endpoint owned/approved by the project
    |           owner. No provider and no credential is shipped with the code.
    | - fixture controlled test responses; never enable outside tests.
    |
    | Geolocation is best effort. A failure never blocks a valid sign-in.
    |
    */

    'geolocation' => [
        'provider' => env('GEOLOCATION_PROVIDER', 'none'),
        'endpoint' => env('GEOLOCATION_ENDPOINT'),
        'api_key' => env('GEOLOCATION_API_KEY'),
        'local_file' => env('GEOLOCATION_LOCAL_FILE'),
        'timeout_seconds' => (int) env('GEOLOCATION_TIMEOUT_SECONDS', 2),
        'cache_minutes' => (int) env('GEOLOCATION_CACHE_MINUTES', 1440),
        'fixture' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Risk assessment
    |--------------------------------------------------------------------------
    |
    | Scores are additive and capped at 100. The classification uses the first
    | threshold the score reaches. A large distance alone never locks an account
    | out: it raises the classification and the notification, and the approved
    | authentication policy still decides whether a session is issued.
    |
    */

    'risk' => [
        'thresholds' => [
            'low' => 0,
            'medium' => 30,
            'high' => 60,
            'critical' => 85,
        ],

        'weights' => [
            'new_device' => 25,
            'new_browser' => 10,
            'new_os' => 10,
            'new_country' => 30,
            'impossible_travel' => 45,
            'significant_distance' => 25,
            'vpn_proxy' => 15,
            'recent_failed_attempts' => 20,
            'blocked_device' => 60,
            'new_passkey' => 10,
        ],

        // Above this implied speed (km/h) two logins cannot be the same person
        // travelling normally. Both distance and elapsed time are required.
        'impossible_travel_kmh' => (float) env('SECURITY_IMPOSSIBLE_TRAVEL_KMH', 900),
        'significant_distance_km' => (float) env('SECURITY_SIGNIFICANT_DISTANCE_KM', 500),
        'min_travel_minutes' => 1,

        'failed_attempt_window_minutes' => 15,
        'failed_attempt_threshold' => 5,

        // From this classification an alert and an email are raised.
        'alert_level' => env('SECURITY_ALERT_LEVEL', 'medium'),

        // A new passkey registered within this many minutes is reported as a
        // contributing signal when it is used to sign in.
        'new_passkey_minutes' => 1440,
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications
    |--------------------------------------------------------------------------
    |
    | Security email is queued and idempotent per login event. A mail outage is
    | recorded on the alert and never blocks the sign-in.
    |
    */

    'notifications' => [
        'queue' => filter_var(env('SECURITY_NOTIFY_QUEUE', true), FILTER_VALIDATE_BOOLEAN),
        'dedupe_minutes' => (int) env('SECURITY_NOTIFY_DEDUPE_MINUTES', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Was-this-you confirmation links
    |--------------------------------------------------------------------------
    |
    | Single use, time limited and bound to one account and one login event. The
    | token is stored as a hash and never grants a session.
    |
    */

    'confirmations' => [
        'expire_minutes' => (int) env('SECURITY_CONFIRMATION_EXPIRE_MINUTES', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention and privacy
    |--------------------------------------------------------------------------
    |
    | Detailed login events are retained for security and audit. Raw IP text is
    | cleared once the shorter raw-IP period has elapsed, keeping the country and
    | city needed for the account's own history.
    |
    */

    'retention' => [
        'login_event_days' => (int) env('SECURITY_LOGIN_EVENT_RETENTION_DAYS', 365),
        'raw_ip_days' => (int) env('SECURITY_RAW_IP_RETENTION_DAYS', 90),
        'confirmation_days' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Administrative access
    |--------------------------------------------------------------------------
    |
    | Raw IP addresses and full device detail are restricted to staff holding
    | this permission. Every other viewer sees a masked address.
    |
    */

    'sensitive_ip_permission' => 'security.login_activity.view_sensitive',

];
