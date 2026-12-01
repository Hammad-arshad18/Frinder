<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToUsers;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Ephemeral — never persisted. The app hides the indicator a few seconds after the last one. */
class UserTyping implements ShouldBroadcastNow
{
    use BroadcastsToUsers, Dispatchable;

    public function __construct(public int $conversationId, public int $userId, public int $recipientId) {}

    protected function recipients(): array
    {
        return [$this->recipientId];
    }

    public function broadcastAs(): string
    {
        return 'user.typing';
    }

    public function broadcastWith(): array
    {
        return ['conversation_id' => $this->conversationId, 'user_id' => $this->userId];
    }
}
