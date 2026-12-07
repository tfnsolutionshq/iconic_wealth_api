<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Brand Identity (used by the central email layout)
    |--------------------------------------------------------------------------
    */

    'brand' => [
        'name' => env('BRAND_NAME', 'Iconic Wealth Hub'),
        'tagline' => env('BRAND_TAGLINE'),
        'support_email' => env('BRAND_SUPPORT_EMAIL'),
        'website' => env('BRAND_WEBSITE'),
        'address' => env('BRAND_ADDRESS'),
        'primary_color' => env('BRAND_PRIMARY_COLOR', '#6D28D9'),
        'tint_color' => env('BRAND_TINT_COLOR', '#F5F3FF'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Frontend
    |--------------------------------------------------------------------------
    |
    | The SPA owns every user-facing page (including password reset). The API
    | only emails links that point back to these routes.
    |
    */

    'frontend' => [
        'url' => env('FRONTEND_URL', 'http://localhost:3000'),
        'password_reset_path' => env('FRONTEND_PASSWORD_RESET_PATH', '/reset-password'),
    ],

    'member_id' => [
        'length' => 6,
        'alphabet' => 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789',
    ],

    'verification' => [
        'code_length' => 6,
        'expires_in_minutes' => 10,
        'max_attempts' => 5,
        'resend_cooldown_seconds' => 60,
        'registration_token_ttl_minutes' => 60,
    ],

    'savings' => [
        'default_minimum_amount' => env('SAVINGS_DEFAULT_MINIMUM_AMOUNT', '10000.00'),
    ],

    'withdrawals' => [
        'min_amount' => env('WITHDRAWAL_MIN_AMOUNT', '1000'),
        // Paid by the member on top of the withdrawal. Mirrors Paystack's transfer fee; the first
        // tier whose `up_to` is not below the amount applies, and null means no upper limit
        'fee_tiers' => [
            ['up_to' => '5000', 'fee' => '10'],
            ['up_to' => '50000', 'fee' => '25'],
            ['up_to' => null, 'fee' => '50'],
        ],
        // Pause after a bank, email, phone or password change
        'security_hold_hours' => (int) env('WITHDRAWAL_SECURITY_HOLD_HOURS', 48),
        // How long Paystack may take to know a transfer before it counts as never sent
        'not_found_grace_minutes' => 30,
    ],

    'super_admin' => [
        'first_name' => env('SUPER_ADMIN_FIRST_NAME', 'Super'),
        'last_name' => env('SUPER_ADMIN_LAST_NAME', 'Admin'),
        'email' => env('SUPER_ADMIN_EMAIL'),
        'phone' => env('SUPER_ADMIN_PHONE'),
        'password' => env('SUPER_ADMIN_PASSWORD'),
    ],

    'admins' => [
        [
            'first_name' => env('ADMIN_ONE_FIRST_NAME', 'Adaeze'),
            'last_name' => env('ADMIN_ONE_LAST_NAME', 'Okafor'),
            'email' => env('ADMIN_ONE_EMAIL', 'admin1@iconic.test'),
            'phone' => env('ADMIN_ONE_PHONE', '+2348000000001'),
            'password' => env('ADMIN_ONE_PASSWORD', 'Password123'),
        ],
        [
            'first_name' => env('ADMIN_TWO_FIRST_NAME', 'Chioma'),
            'last_name' => env('ADMIN_TWO_LAST_NAME', 'Balogun'),
            'email' => env('ADMIN_TWO_EMAIL', 'admin2@iconic.test'),
            'phone' => env('ADMIN_TWO_PHONE', '+2348000000002'),
            'password' => env('ADMIN_TWO_PASSWORD', 'Password123'),
        ],
    ],

    'states' => [
        'Abia',
        'Adamawa',
        'Akwa Ibom',
        'Anambra',
        'Bauchi',
        'Bayelsa',
        'Benue',
        'Borno',
        'Cross River',
        'Delta',
        'Ebonyi',
        'Edo',
        'Ekiti',
        'Enugu',
        'FCT',
        'Gombe',
        'Imo',
        'Jigawa',
        'Kaduna',
        'Kano',
        'Katsina',
        'Kebbi',
        'Kogi',
        'Kwara',
        'Lagos',
        'Nasarawa',
        'Niger',
        'Ogun',
        'Ondo',
        'Osun',
        'Oyo',
        'Plateau',
        'Rivers',
        'Sokoto',
        'Taraba',
        'Yobe',
        'Zamfara',
    ],

];
