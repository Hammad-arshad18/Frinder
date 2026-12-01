<?php

namespace Tests\Concerns;

use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Support\Facades\Broadcast;

/** Records what would be published to Ably instead of sending it (same spy as RealtimeTest). */
trait SpiesOnBroadcasts
{
    /** @var list<array{channels: list<string>, event: string, payload: array}> */
    protected array $published = [];

    protected function spyOnBroadcasts(): void
    {
        $spy = new class($this->published) extends Broadcaster
        {
            public function __construct(private array &$log) {}

            public function auth($request) {}

            public function validAuthenticationResponse($request, $result) {}

            public function broadcast(array $channels, $event, array $payload = [])
            {
                $this->log[] = [
                    'channels' => array_map('strval', $channels),
                    'event' => $event,
                    'payload' => collect($payload)->except('socket')->all(),
                ];
            }
        };

        Broadcast::extend('spy', fn () => $spy);
        config(['broadcasting.connections.spy' => ['driver' => 'spy'], 'broadcasting.default' => 'spy']);
    }

    protected function published(string $event): array
    {
        return array_values(array_filter($this->published, fn ($p) => $p['event'] === $event));
    }
}
