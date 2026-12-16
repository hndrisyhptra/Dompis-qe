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

    'aiss_google_sheets' => [
        'spreadsheet_id' => env('AISS_GOOGLE_SHEET_ID', '1aM9UD5dUZRXThO4tawskJKMHf3ib4XMlaBVzY0oiL6M'),
        'sheet_name' => env('AISS_GOOGLE_SHEET_TAB', 'DETAIL ALL LOP'),
        'credentials_path' => env('AISS_GOOGLE_CREDENTIALS'),
        'sync_user_id' => env('AISS_GOOGLE_SYNC_USER_ID'),
    ],

];
