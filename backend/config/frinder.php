<?php

return [

    /*
    | Photo moderation. Without an NSFW-scoring service configured, uploads are
    | approved automatically in local/dev. In production set this to false so
    | every upload waits in the admin review queue (`GET /api/admin/photos`).
    */
    'photos' => [
        'auto_approve' => env('PHOTOS_AUTO_APPROVE', true),
        'disk' => env('PHOTOS_DISK', 'public'),
        'max_upload_kb' => 10240,
        'sizes' => [
            'full' => 1440,
            'medium' => 720,
            'thumb' => 320,
        ],
        'per_day' => 20,
    ],

    'discovery' => [
        'page_size' => 20,
        // Candidates scored per request before pagination; keep bounded for latency.
        'candidate_pool' => 400,
    ],

    'limits' => [
        'swipes_per_day' => 500,
        'reports_per_day' => 10,
        'messages_per_minute' => 20,
        // Flagged (link / phone / profanity) messages allowed per hour before sends are throttled.
        'flagged_messages_per_hour' => 5,
    ],

    'accounts' => [
        // Soft-deleted accounts are hard-purged after this many days.
        'purge_after_days' => 30,
        // Sanctum tokens expire after this many minutes (30 days).
        'token_ttl_minutes' => 60 * 24 * 30,
    ],

    // Live chat over Ably (BROADCAST_CONNECTION=ably + ABLY_KEY). Without it the app polls.
    'realtime' => [
        // Lifetime of the subscribe-only Ably tokens handed to the app; Ably renews them automatically.
        'token_ttl_minutes' => (int) env('ABLY_TOKEN_TTL_MINUTES', 60),
    ],

    // The Android build offered on the homepage. The file lives in the web root (public_html on Hostinger).
    'android' => [
        'version' => '1.0.0',
        'apk' => 'downloads/Frinder-1.0.0.apk',
        'min_android' => '7.0',
    ],

    // Bump a version to require users to re-accept on next login.
    'legal' => [
        'terms_version' => '2026-12-01',
        'privacy_version' => '2026-12-01',
    ],
];
