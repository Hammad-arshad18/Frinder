<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToUsers;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Unmatch or block: the chat disappears for both people straight away. */
class MatchRemoved implements ShouldBroadcastNow
{
    use BroadcastsToUsers, Dispatchable;

    /** @param list<int> $userIds */
    public function __construct(public int $matchId, public ?int $conversationId, public array $userIds) {}

    protected function recipients(): array
    {
        return $this->userIds;
    }

    public function broadcastAs(): string
    {
        return 'match.removed';
    }

    public function broadcastWith(): array
    {
        return ['match_id' => $this->matchId, 'conversation_id' => $this->conversationId];
    }
}
