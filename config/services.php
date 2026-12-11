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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Tarik Data dari Data Center lain (lihat App\Services\TarikData).
    'tarik_data' => [
        // Izinkan sumber di jaringan lokal/internal (mis. http://datacenter.test).
        'izinkan_lokal' => (bool) env('TARIK_DATA_IZINKAN_LOKAL', false),
        // Jeda antar-permintaan ke sumber (milidetik), supaya tidak membebani peladennya.
        'jeda_ms' => (int) env('TARIK_DATA_JEDA_MS', 200),
    ],

];
