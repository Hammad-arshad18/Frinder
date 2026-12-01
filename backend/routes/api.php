<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\Admin\PhotoController as AdminPhotoController;
use App\Http\Controllers\Api\Admin\ReportController as AdminReportController;
use App\Http\Controllers\Api\Admin\TrustController as AdminTrustController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BlockController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\DiscoveryController;
use App\Http\Controllers\Api\LegalController;
use App\Http\Controllers\Api\LikeController;
use App\Http\Controllers\Api\MatchController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PhotoController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\RealtimeController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SecurityController;
use App\Http\Controllers\Api\SwipeController;
use Illuminate\Support\Facades\Route;

/*
| Middleware layers
|  auth:sanctum   — bearer token
|  active         — suspended / banned accounts are stopped here (403 + code)
|  verified.email — the whole app (profile, photos, discovery, chat…) waits for the emailed code
|                   (403 + code). Only auth/*, account deletion/export and device removal stay open.
|  touch          — keeps last_active_at fresh for ranking
*/

Route::get('legal/{doc}', [LegalController::class, 'show'])->whereIn('doc', ['terms', 'privacy', 'guidelines', 'safety']);

Route::prefix('auth')->group(function () {
    Route::post('register', [AuthController::class, 'register'])->middleware('throttle:register');
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:password-forgot');
    Route::post('password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AuthController::class, 'me']);
        Route::post('logout', [AuthController::class, 'logout']);
        Route::post('email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:otp-verify');
        Route::post('email/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:otp-resend');

        // A stolen token must not be enough to guess the password: 5 tries per 10 minutes.
        Route::put('password', [SecurityController::class, 'changePassword'])->middleware('throttle:5,10');
        Route::get('sessions', [SecurityController::class, 'sessions']);
        Route::post('sessions/revoke-others', [SecurityController::class, 'revokeOthers']);
        Route::delete('sessions/{id}', [SecurityController::class, 'revoke'])->whereNumber('id');
    });
});

Route::middleware('auth:sanctum')->group(function () {
    // Always reachable, even when suspended — Apple/Google require in-app deletion and export.
    Route::delete('account', [AccountController::class, 'destroy'])->middleware('throttle:5,10');
    Route::get('account/export', [AccountController::class, 'export'])->middleware('throttle:5,60');

    // Signing out must always be able to drop this phone's push token.
    Route::delete('devices', [DeviceController::class, 'destroy'])->middleware('active');

    Route::middleware(['active', 'verified.email', 'touch'])->group(function () {
        Route::get('profile', [ProfileController::class, 'show']);
        Route::put('profile', [ProfileController::class, 'update']);
        Route::post('profile/location', [ProfileController::class, 'updateLocation'])->middleware('throttle:30,1');
        Route::post('profile/photos', [PhotoController::class, 'store'])->middleware('throttle:photos');
        Route::post('profile/photos/reorder', [PhotoController::class, 'reorder']);
        Route::delete('profile/photos/{photo}', [PhotoController::class, 'destroy']);

        Route::post('devices', [DeviceController::class, 'store']);

        Route::get('notifications', [NotificationController::class, 'index']);
        Route::post('notifications/read-all', [NotificationController::class, 'readAll']);
        Route::post('notifications/{id}/read', [NotificationController::class, 'read']);

        Route::get('blocks', [BlockController::class, 'index']);
        Route::post('blocks', [BlockController::class, 'store']);
        Route::delete('blocks/{user}', [BlockController::class, 'destroy'])->whereNumber('user');
        Route::post('reports', [ReportController::class, 'store'])->middleware('throttle:reports');

        // Generous for a person, tight for a scraper.
        Route::get('discover', [DiscoveryController::class, 'index'])->middleware('throttle:60,1');
        Route::get('users/{user}', [DiscoveryController::class, 'show'])->middleware('throttle:90,1');

        Route::post('swipes', [SwipeController::class, 'store'])->middleware('throttle:swipes');
        Route::get('swipes/quota', [SwipeController::class, 'quota']);
        Route::post('swipes/rewind', [SwipeController::class, 'rewind']);

        Route::get('likes', [LikeController::class, 'index']);

        Route::post('realtime/token', [RealtimeController::class, 'token'])->middleware('throttle:30,1');

        Route::get('matches', [MatchController::class, 'index']);
        Route::delete('matches/{match}', [MatchController::class, 'destroy']);

        Route::get('conversations', [ConversationController::class, 'index']);
        Route::get('conversations/unread', [ConversationController::class, 'unread']);
        Route::get('conversations/{conversation}', [ConversationController::class, 'show']);
        Route::get('conversations/{conversation}/messages', [ConversationController::class, 'messages']);
        Route::post('conversations/{conversation}/messages', [ConversationController::class, 'send'])->middleware('throttle:messages');
        Route::post('conversations/{conversation}/read', [ConversationController::class, 'read']);
        Route::post('conversations/{conversation}/messages/{message}/reaction', [ConversationController::class, 'react'])->middleware('throttle:60,1');
        Route::post('conversations/{conversation}/typing', [ConversationController::class, 'typing'])->middleware('throttle:30,1');

        Route::prefix('admin')->middleware('admin')->group(function () {
            Route::get('reports', [AdminReportController::class, 'index']);
            Route::post('reports/{report}/resolve', [AdminReportController::class, 'resolve']);
            Route::get('photos', [AdminPhotoController::class, 'index']);
            Route::post('photos/{photo}/review', [AdminPhotoController::class, 'review']);
            Route::post('users/{user}/status', [AdminUserController::class, 'setStatus']);
            Route::get('users/{user}/actions', [AdminUserController::class, 'actions']);
            Route::get('risk', [AdminTrustController::class, 'index']);
            Route::post('users/{user}/risk', [AdminTrustController::class, 'evaluate']);
            Route::get('metrics/matching', [AdminTrustController::class, 'metrics']);
        });
    });
});
