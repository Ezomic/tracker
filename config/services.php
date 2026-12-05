<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'github' => [
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
        'docs_token' => env('GITHUB_DOCS_TOKEN'),
        // The only organization whose projects may use that token. Unset: none.
        'docs_organization_id' => env('GITHUB_DOCS_ORGANIZATION_ID'),
    ],

    'notion' => [
        'api_key' => env('NOTION_API_KEY'),
        'version' => '2026-03-11',
    ],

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

    'thijssensoftware' => [
        'base_url' => env('THIJSSENSOFTWARE_ID_URL'),
        'client_id' => env('THIJSSENSOFTWARE_ID_CLIENT_ID'),
        'client_secret' => env('THIJSSENSOFTWARE_ID_CLIENT_SECRET'),
        'slug' => env('THIJSSENSOFTWARE_ID_APP_SLUG', 'tracker'),
        'portal_cache_ttl' => (int) env('THIJSSENSOFTWARE_ID_PORTAL_TTL', 300),
    ],

    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL') ?: 'claude-opus-5-5',
    ],

];
