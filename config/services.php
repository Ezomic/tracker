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
        // Starts the Claude workflow (Actions: write); trusted organization only, like the docs token.
        'agent_token' => env('GITHUB_AGENT_TOKEN'),
        // The only organization whose projects may use that token. Unset: none.
        'docs_organization_id' => env('GITHUB_DOCS_ORGANIZATION_ID'),
        // Repositories the build status watches besides those the trusted organization's projects
        // link, comma separated owner/name (e.g. the runner hosts' own repository).
        'build_status_repositories' => env('GITHUB_BUILD_STATUS_REPOS', ''),
    ],

    // The CI artifact store on the build server of the organization's runners (S3 API, Garage):
    // runs of the owner's repositories leave their artifacts there as
    // <repository>-<bucket>/<run id>/<artifact>.zip, and GitHub's artifacts only as a fallback.
    // reader_key is "<key id>:<secret>" of a key that may only read. Unset: GitHub's only.
    'artifact_store' => [
        'url' => env('ARTIFACT_STORE_URL'),
        'reader_key' => env('ARTIFACT_STORE_READER_KEY'),
        'owner' => env('ARTIFACT_STORE_OWNER', 'personabledevelopment'),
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
        // Sonnet rather than Haiku: Haiku rated the same unchanged ticket differently from one check to the next.
        'readiness_model' => env('ANTHROPIC_READINESS_MODEL') ?: 'claude-sonnet-5-5',
        // Replies in a ticket's chat on the AI tab: many short calls, so a cheaper model than rewrites.
        'chat_model' => env('ANTHROPIC_CHAT_MODEL') ?: 'claude-sonnet-5-5',
    ],

];
