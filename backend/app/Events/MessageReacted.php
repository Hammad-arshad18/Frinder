<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToUsers;
use App\Models\Message;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** A reaction was set or cleared (`reaction: null`). Goes to both people so every device agrees. */
class MessageReacted implements ShouldBroadcastNow
{
    use BroadcastsToUsers, Dispatchable;

    public function __construct(public Message $message, public int $reactorId, public int $otherId) {}

    protected function recipients(): array
    {
        return [$this->reactorId, $this->otherId];
    }

    public function broadcastAs(): string
    {
        return 'message.reacted';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->message->conversation_id,
            'message_id' => $this->message->id,
            'reaction' => $this->message->reaction,
            'user_id' => $this->reactorId,
        ];
    }
}
