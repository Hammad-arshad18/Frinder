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

    /*
    | Conversation chemistry ("Resonance"): ranks pairs by how well their chat styles go together,
    | learned from how real conversations went. Outcomes are always logged and the model is
    | always trained (`php artisan frinder:chemistry`), but it only changes the deck when
    | `ranking` is on AND a trained model has passed its own backtest.
    */
    'chemistry' => [
        'ranking' => (bool) env('FRINDER_CHEMISTRY_RANKING', false),
        // Show "Your chat styles tend to click" as a reason. Keep off until ranking is proven:
        // telling people they click makes them talk, which would flatter the model's own numbers.
        'explain' => (bool) env('FRINDER_CHEMISTRY_EXPLAIN', false),
        // A "real conversation": inside this many days of matching, both people sent at least
        // `min_messages_each` messages with at least `min_turns` changes of speaker.
        'horizon_days' => 14,
        'min_messages_each' => 3,
        'min_turns' => 4,
        // The most chemistry may move a score: exp(±0.3) is roughly ×0.74 to ×1.35.
        'max_logit' => 0.3,
        // Share of pairs that never get a chemistry adjustment: the control group.
        'holdout_percent' => 15,
        // Evidence needed before a model may go live.
        'min_labelled' => 300,
        'min_positives' => 60,
        'min_auc_gain' => 0.01,
        // The backtest is inconclusive with fewer real conversations (or fewer failures) than this to predict.
        'min_test_class' => 30,
        'ridge' => 1.0,
        // Numbers-only outcome rows are deleted this long after the conversation ended.
        'retention_days' => 365,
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
        'privacy_version' => '2026-12-01.2',
    ],
];
