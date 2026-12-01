<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PushToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class DeviceController extends Controller
{
    /** POST /devices {token, platform} — register an Expo push token. A token moves with whoever logs in last. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:255', 'regex:/^(ExponentPushToken|ExpoPushToken)\[.+\]$/'],
            'platform' => ['required', Rule::in(['ios', 'android', 'web'])],
        ]);

        $device = PushToken::updateOrCreate(
            ['token' => $data['token']],
            ['user_id' => $request->user()->id, 'platform' => $data['platform'], 'last_used_at' => now()],
        );

        return response()->json(['id' => $device->id], 201);
    }

    /** DELETE /devices — called on logout with the device's token. */
    public function destroy(Request $request): Response
    {
        $data = $request->validate(['token' => ['required', 'string']]);

        PushToken::where('user_id', $request->user()->id)->where('token', $data['token'])->delete();

        return response()->noContent();
    }
}
