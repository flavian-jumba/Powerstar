<?php

return [

    /*
    |--------------------------------------------------------------------------
    | M-Pesa Daraja Environment
    |--------------------------------------------------------------------------
    |
    | Either "sandbox" or "production". This value selects which Safaricom
    | Daraja base URL is used for every outbound API call.
    |
    */

    'env' => env('MPESA_ENV', 'sandbox'),

    /*
    |--------------------------------------------------------------------------
    | Daraja Base URL
    |--------------------------------------------------------------------------
    |
    | Resolved from the environment above. Never append a trailing slash here,
    | the service concatenates absolute paths onto this value.
    |
    */

    'base_url' => env('MPESA_ENV', 'sandbox') === 'production'
        ? 'https://api.safaricom.co.ke'
        : 'https://sandbox.safaricom.co.ke',

    /*
    |--------------------------------------------------------------------------
    | API Credentials
    |--------------------------------------------------------------------------
    |
    | Issued from the Daraja developer portal. These must only ever live in
    | the .env file, never committed to source control.
    |
    */

    'consumer_key' => env('MPESA_CONSUMER_KEY'),

    'consumer_secret' => env('MPESA_CONSUMER_SECRET'),

    /*
    |--------------------------------------------------------------------------
    | Lipa na M-Pesa Online (STK Push)
    |--------------------------------------------------------------------------
    |
    | The shortcode is the Paybill / Till number receiving funds, and the
    | passkey is used to build the base64 request password.
    |
    */

    'shortcode' => env('MPESA_SHORTCODE'),

    'passkey' => env('MPESA_PASSKEY'),

    /*
    |--------------------------------------------------------------------------
    | Callback URL
    |--------------------------------------------------------------------------
    |
    | Safaricom POSTs the STK result here. It must be a publicly reachable
    | HTTPS URL, so during local development this needs to be a tunnel
    | (ngrok, expose) pointing at /api/mpesa/callback.
    |
    */

    'callback_url' => env('MPESA_CALLBACK_URL'),

    /*
    |--------------------------------------------------------------------------
    | HTTP & Token Settings
    |--------------------------------------------------------------------------
    |
    | Safaricom access tokens are valid for 3599 seconds. We cache ours for
    | slightly less so a token is never used on the edge of expiry.
    |
    */

    'timeout' => env('MPESA_TIMEOUT', 30),

    'token_cache_key' => 'mpesa_access_token',

    'token_cache_ttl' => 3300,

];
