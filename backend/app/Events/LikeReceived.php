<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToUsers;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Someone liked (or super-liked) you without it being a match yet: refresh the likes list and badge. */
class LikeReceived implements ShouldBroadcastNow
{
    use BroadcastsToUsers, Dispatchable;

    public function __construct(public int $likerId, public int $likedId, public bool $super) {}

    protected function recipients(): array
    {
        return [$this->likedId];
    }

    public function broadcastAs(): string
    {
        return 'like.received';
    }

    public function broadcastWith(): array
    {
        return [
            'user_id' => $this->likerId,
            'super' => $this->super,
        ];
    }
}
