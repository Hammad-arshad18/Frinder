<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\AblyBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;

/**
 * Live delivery over Ably.
 *
 * Every signed-in person subscribes to exactly one channel, `private:user.{id}`, and the API
 * publishes chat, typing, read-receipt and match events to the right people's channels.
 * The app gets a short-lived Ably token that can only subscribe to its own channel,
 * so nobody can listen in on someone else's messages and the app never sees the API key.
 *
 * When Ably isn't configured nothing is published and the app falls back to polling.
 */
class Realtime
{
    public function __construct(private BroadcastManager $broadcast) {}

    public function enabled(): bool
    {
        return config('broadcasting.default') === 'ably'
            && filled(config('broadcasting.connections.ably.key'));
    }

    /** The Ably channel name for a user. Laravel's `private-user.5` becomes Ably's `private:user.5`. */
    public static function channelFor(int $userId): string
    {
        return "private:user.{$userId}";
    }

    /** Broadcast an event without ever failing the request that triggered it. */
    public function send(object $event): void
    {
        // An "ably" connection without a key would throw on every call; skip quietly instead.
        if (config('broadcasting.default') === 'ably' && ! $this->enabled()) {
            return;
        }

        rescue(fn () => $this->broadcast->event($event), report: true);
    }

    /**
     * A signed Ably token request, created locally (no network call). The app exchanges it with
     * Ably for a token that can subscribe to its own channel and nothing else.
     *
     * @return array<string, mixed>
     */
    public function tokenRequestFor(User $user): array
    {
        /** @var AblyBroadcaster $driver */
        $driver = $this->broadcast->connection('ably');

        $request = $driver->getAbly()->auth->createTokenRequest([
            'clientId' => "user-{$user->id}",
            'ttl' => config('frinder.realtime.token_ttl_minutes') * 60 * 1000,
            'capability' => [self::channelFor($user->id) => ['subscribe']],
        ]);

        return $request->toArray();
    }
}
