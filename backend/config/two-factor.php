<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Issuer
    |--------------------------------------------------------------------------
    |
    | The label shown beside the account in Google Authenticator, Microsoft
    | Authenticator and other RFC 6238 compatible applications.
    |
    */

    'issuer' => env('TWO_FACTOR_ISSUER', env('APP_NAME', 'Special Delicacies')),

    /*
    |--------------------------------------------------------------------------
    | TOTP parameters (RFC 6238)
    |--------------------------------------------------------------------------
    |
    | Six digits, a 30 second period and a one-step clock-drift tolerance are the
    | interoperable defaults understood by every mainstream authenticator app.
    |
    */

    'digits' => 6,
    'period' => 30,
    'window' => 1,

    /*
    |--------------------------------------------------------------------------
    | Challenge lifetimes
    |--------------------------------------------------------------------------
    |
    | A pending login challenge is short lived and single purpose. A pending
    | enrollment (used to complete a mandatory staff enrollment straight after
    | password verification) is slightly longer because the user must install
    | an authenticator application first.
    |
    */

    'login_challenge_minutes' => 5,
    'enrollment_challenge_minutes' => 15,
    'max_attempts' => 5,

    /*
    |--------------------------------------------------------------------------
    | Recovery codes
    |--------------------------------------------------------------------------
    */

    'recovery_code_count' => 10,

    /*
    |--------------------------------------------------------------------------
    | Trusted devices
    |--------------------------------------------------------------------------
    |
    | After a successful second-factor verification the user may explicitly
    | trust the current browser. Only a hash of the device token is stored.
    |
    */

    'trusted_device_days' => (int) env('TWO_FACTOR_TRUSTED_DEVICE_DAYS', 30),

];
