<?php

namespace App\Notifications\Channels;

use App\Models\PushToken;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends notifications through the free Expo Push API.
 * Notifications using this channel implement `toExpo($notifiable): array` returning
 * ['title' => ..., 'body' => ..., 'data' => [...]].
 */
class ExpoPushChannel
{
    public const ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    public function send(object $notifiable, Notification $notification): void
    {
        $tokens = $notifiable->routeNotificationFor('expo', $notification);

        if (empty($tokens) || ! method_exists($notification, 'toExpo')) {
            return;
        }

        $payload = $notification->toExpo($notifiable);

        $messages = array_map(fn (string $token) => [
            'to' => $token,
            'title' => $payload['title'],
            'body' => $payload['body'],
            'data' => $payload['data'] ?? [],
            'sound' => 'default',
            'channelId' => $payload['channel'] ?? 'default',
        ], array_values($tokens));

        $response = Http::timeout(10)
            ->acceptJson()
            ->when(config('services.expo.access_token'), fn ($http, $token) => $http->withToken($token))
            ->post(self::ENDPOINT, $messages);

        if ($response->failed()) {
            Log::warning('Expo push failed', ['status' => $response->status(), 'body' => $response->body()]);

            return;
        }

        // Prune tokens Expo tells us are dead, so we stop sending to uninstalled apps.
        foreach ((array) $response->json('data', []) as $i => $ticket) {
            if (($ticket['details']['error'] ?? null) === 'DeviceNotRegistered' && isset($messages[$i])) {
                PushToken::where('token', $messages[$i]['to'])->delete();
            }
        }
    }
}
