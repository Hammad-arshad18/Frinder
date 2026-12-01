<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToUsers;
use App\Models\MatchRecord;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Lets both people's match lists and inbox refresh the moment they match. */
class MatchCreated implements ShouldBroadcastNow
{
    use BroadcastsToUsers, Dispatchable;

    public function __construct(public MatchRecord $match) {}

    protected function recipients(): array
    {
        return [$this->match->user_one_id, $this->match->user_two_id];
    }

    public function broadcastAs(): string
    {
        return 'match.created';
    }

    public function broadcastWith(): array
    {
        return [
            'match_id' => $this->match->id,
            'conversation_id' => $this->match->conversation?->id,
        ];
    }
}
