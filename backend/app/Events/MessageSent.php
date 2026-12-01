<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToUsers;
use App\Models\Message;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Goes to both people: the recipient sees it live, and the sender's other devices stay in sync.
 * `client_id` lets the sending device match it to its optimistic bubble.
 */
class MessageSent implements ShouldBroadcastNow
{
    use BroadcastsToUsers, Dispatchable;

    public function __construct(public Message $message, public int $recipientId) {}

    protected function recipients(): array
    {
        return [$this->message->sender_id, $this->recipientId];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        return [
            'id' => $this->message->id,
            'conversation_id' => $this->message->conversation_id,
            'sender_id' => $this->message->sender_id,
            'body' => $this->message->body,
            'client_id' => $this->message->client_id,
            'reaction' => $this->message->reaction,
            // Shown only under the other person's messages; the app ignores it on your own.
            'safety_notice' => $this->message->safetyNotice(),
            'read_at' => null,
            'created_at' => $this->message->created_at?->toIso8601String(),
        ];
    }
}
