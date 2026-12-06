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

    'mercado_pago' => [
        'reconcile_enabled' => env('MERCADO_PAGO_RECONCILE_ENABLED', false),
    ],
    'native_store' => [
        'sandbox_enabled'=>env('NATIVE_STORE_SANDBOX_ENABLED',false),
        'notifications_enabled'=>env('NATIVE_STORE_NOTIFICATIONS_ENABLED',false),
        'google_push_audience'=>env('NATIVE_STORE_GOOGLE_PUSH_AUDIENCE',''),
        'google_push_email'=>env('NATIVE_STORE_GOOGLE_PUSH_EMAIL',''),
        'google_push_subject'=>env('NATIVE_STORE_GOOGLE_PUSH_SUBJECT',''),
        'google_push_subscription'=>env('NATIVE_STORE_GOOGLE_PUSH_SUBSCRIPTION',''),
        'google_package'=>env('NATIVE_STORE_GOOGLE_PACKAGE',''),
        'google_credentials_path'=>env('NATIVE_STORE_GOOGLE_CREDENTIALS_PATH',''),
        'apple_bundle'=>env('NATIVE_STORE_APPLE_BUNDLE',''),
        'apple_issuer'=>env('NATIVE_STORE_APPLE_ISSUER',''),
        'apple_key_id'=>env('NATIVE_STORE_APPLE_KEY_ID',''),
        'apple_key_path'=>env('NATIVE_STORE_APPLE_KEY_PATH',''),
        'apple_root_path'=>env('NATIVE_STORE_APPLE_ROOT_PATH',''),
    ],
    'fcm' => [
        'enabled' => env('FCM_ENABLED', false),
        'project_id' => env('FCM_PROJECT_ID', ''),
        'credentials_path' => env('FCM_CREDENTIALS_PATH', ''),
    ],
    'expo_push' => [
        'enabled' => env('EXPO_PUSH_ENABLED', false),
        'access_token' => env('EXPO_PUSH_ACCESS_TOKEN', ''),
    ],

    'privacy_closure' => [
        'enabled' => env('PRIVACY_CLOSURE_ENABLED', false),
        'policy_version' => env('PRIVACY_CLOSURE_POLICY_VERSION', ''),
    ],

    'apple_native' => [
        'enabled' => env('APPLE_NATIVE_ENABLED', false),
        'audience' => env('APPLE_NATIVE_AUDIENCE', ''),
        'team_id' => env('APPLE_NATIVE_TEAM_ID', ''),
        'key_id' => env('APPLE_NATIVE_KEY_ID', ''),
        'private_key' => env('APPLE_NATIVE_PRIVATE_KEY', ''),
        'exchange_required' => env('APPLE_NATIVE_EXCHANGE_REQUIRED', false),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('FRONTEND_URL', 'http://localhost:5173').'/auth/login'),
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

    // Tokens somente no Laravel. Nenhuma URL remota é aceita do navegador.
    'vehicle_plate' => [
        'token' => env('PLACAEFIPE_API_KEY', ''),
    ],
    'vehicle_fipe' => [
        'token' => env('PARALLELUM_FIPE_TOKEN', ''),
    ],
    'vehicle_catalog' => [
        'provider' => env('VEHICLE_CATALOG_PROVIDER', 'parallelum'),
        'apifipe' => [
            'base_url' => env('APIFIPE_API_BASE_URL', 'https://api.apifipe.com.br'),
            'token' => env('APIFIPE_API_TOKEN', ''),
        ],
    ],
];
