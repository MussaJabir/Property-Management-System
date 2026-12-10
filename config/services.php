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

    // NextSMS (one BJP account). Each client's sender name is registered under
    // it; PMS counts each client's SMS itself. In test mode the /test/
    // endpoints are used: nothing is sent or charged.
    'nextsms' => [
        'token' => env('NEXTSMS_TOKEN'),
        'base_url' => env('NEXTSMS_BASE_URL', 'https://messaging-service.co.tz'),
        // Sender for BJP's own messages (staff activation links).
        'platform_sender' => env('NEXTSMS_PLATFORM_SENDER', 'BJP TECH'),
        'test_mode' => (bool) env('NEXTSMS_TEST_MODE', env('APP_ENV', 'production') !== 'production'),
        // Secret part of the delivery-report address given to NextSMS.
        'callback_secret' => env('NEXTSMS_CALLBACK_SECRET'),
    ],

    // Selcom Checkout API. Each client brings its own vendor ID, key and
    // secret (Settings → Payments); only Selcom's addresses live here.
    // Selcom gives these out with the API keys, so there are no defaults.
    'selcom' => [
        'sandbox_url' => env('SELCOM_SANDBOX_URL'),
        'live_url' => env('SELCOM_LIVE_URL'),
        'timeout' => (int) env('SELCOM_TIMEOUT', 30),
    ],

    // BJP Technologies' own WhatsApp: "List your property" on the
    // marketplace opens a chat with this number.
    'bjp' => [
        'whatsapp' => env('BJP_WHATSAPP', '255764764011'),
    ],

    // Play Store app (Trusted Web Activity). The SHA-256 fingerprints of the
    // keys that sign the Android app, comma separated: our upload key and
    // Google's app-signing key from Play Console. Served as assetlinks.json
    // so the app opens PMS full-screen without a browser bar.
    'android' => [
        'package' => env('ANDROID_PACKAGE', 'tz.co.bjptechnologies.pms'),
        'sha256_fingerprints' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('ANDROID_SHA256_FINGERPRINTS', '')),
        ))),
    ],

];
