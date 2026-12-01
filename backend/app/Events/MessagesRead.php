<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToUsers;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Read receipt: tells the sender their messages up to `last_read_id` were seen. */
class MessagesRead implements ShouldBroadcastNow
{
    use BroadcastsToUsers, Dispatchable;

    public function __construct(
        public int $conversationId,
        public int $readerId,
        public int $senderId,
        public int $lastReadId,
    ) {}

    protected function recipients(): array
    {
        return [$this->senderId];
    }

    public function broadcastAs(): string
    {
        return 'messages.read';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'reader_id' => $this->readerId,
            'last_read_id' => $this->lastReadId,
        ];
    }
}
