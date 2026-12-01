<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RealtimeController extends Controller
{
    /**
     * POST /realtime/token — a signed Ably token request that can only subscribe to the caller's
     * own channel. The app passes it to Ably's `authCallback`; Ably calls back here to renew.
     * 503 `realtime_disabled` when Ably isn't configured, so the app knows to poll instead.
     */
    public function token(Request $request, Realtime $realtime): JsonResponse
    {
        if (! $realtime->enabled()) {
            return response()->json([
                'message' => 'Live updates are not available right now.',
                'code' => 'realtime_disabled',
            ], 503);
        }

        $user = $request->user();

        return response()->json([
            'token_request' => $realtime->tokenRequestFor($user),
            'channel' => Realtime::channelFor($user->id),
        ]);
    }
}
