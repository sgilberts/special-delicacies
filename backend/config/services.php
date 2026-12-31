<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SMS OTP delivery (DEC-08)
    |--------------------------------------------------------------------------
    |
    | Customer phone verification is delivered through Arkesel. Set
    | SMS_PROVIDER=arkesel and provide the API key and registered sender ID to
    | enable delivery; when they are absent the application refuses to send
    | (UnavailableSmsOtpDelivery) instead of pretending a code was delivered.
    |
    */
    'sms' => [
        'provider' => env('SMS_PROVIDER', 'none'),
        'endpoint' => env('ARKESEL_SMS_ENDPOINT', 'https://sms.arkesel.com/api/v2/sms/send'),
        'timeout' => (int) env('SMS_TIMEOUT_SECONDS', 10),
        'connect_timeout' => (int) env('SMS_CONNECT_TIMEOUT_SECONDS', 5),
        'arkesel' => [
            'api_key' => env('ARKESEL_SMS_API_KEY'),
            'sender_id' => env('ARKESEL_SMS_SENDER_ID'),
            'sandbox' => filter_var(env('ARKESEL_SMS_SANDBOX', false), FILTER_VALIDATE_BOOLEAN),
        ],
        'hubtel' => [
            'endpoint' => env('HUBTEL_SMS_ENDPOINT', 'https://sms.hubtel.com/v1/messages/send'),
            'client_id' => env('HUBTEL_SMS_CLIENT_ID'),
            'client_secret' => env('HUBTEL_SMS_CLIENT_SECRET'),
            'sender_id' => env('HUBTEL_SMS_SENDER_ID'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI Culinary Intelligence
    |--------------------------------------------------------------------------
    |
    | An optional OpenAI-compatible chat endpoint. Without a key the culinary
    | workspace answers from the bundled offline knowledge base and labels every
    | answer as such — it never claims a cloud model ran without a connection.
    |
    */
    'culinary' => [
        'api_key' => env('AI_CULINARY_API_KEY'),
        'base_url' => rtrim((string) env('AI_CULINARY_BASE_URL', 'https://api.openai.com/v1'), '/'),
        'model' => env('AI_CULINARY_MODEL', 'gpt-4o-mini'),
        'timeout' => (int) env('AI_CULINARY_TIMEOUT_SECONDS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | GitHub (Deployment Sync & Build)
    |--------------------------------------------------------------------------
    |
    | A server-wide fallback credential for the Sync & Build Manager. The token
    | saved in the deployment panel wins; this value lets a host be provisioned
    | from its environment file without ever typing the token into a browser.
    | It is never returned by the API and never written to an operation log.
    |
    */
    'github' => [
        'token' => env('GITHUB_TOKEN'),
        'api_url' => rtrim((string) env('GITHUB_API_URL', 'https://api.github.com'), '/'),
        'timeout' => (int) env('GITHUB_TIMEOUT_SECONDS', 20),
    ],

];
