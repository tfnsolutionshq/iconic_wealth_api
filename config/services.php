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

    'paystack' => [
        'public_key' => env('PAYSTACK_PUBLIC_KEY_ICONIC'),
        'secret_key' => env('PAYSTACK_SECRET_KEY_ICONIC'),
        'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
        'verify_accounts' => env('PAYSTACK_VERIFY_ACCOUNTS', true),
        'callback_url' => env('PAYSTACK_CALLBACK_URL'),
    ],

    'sms' => [
        'driver' => env('SMS_DRIVER'),
    ],

    'termii' => [
        'api_key' => env('TERMII_API_KEY'),
        'base_url' => env('TERMII_BASE_URL', 'https://v3.api.termii.com'),
        'from' => env('TERMII_SMS_FROM', 'N-Alert'),
        'channel' => env('TERMII_SMS_CHANNEL', 'dnd'),
        'fallback_channel' => env('TERMII_SMS_FALLBACK_CHANNEL', 'generic'),
    ],

];
