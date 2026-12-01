<?php

namespace App\Notifications;

use App\Models\Message;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class NewMessage extends Notification implements ShouldQueue
{
    use Queueable;

    /** At most one push per conversation in this window; later messages are batched into the inbox. */
    public const PUSH_BATCH_SECONDS = 300;

    public function __construct(public Message $message) {}

    public function via(object $notifiable): array
    {
        $channels = ['database'];

        $key = "push:conversation:{$this->message->conversation_id}:user:{$notifiable->id}";

        if ($notifiable->notificationPreferences()['messages']
            && ! $notifiable->inQuietHours()
            && Cache::add($key, true, self::PUSH_BATCH_SECONDS)) {
            $channels[] = ExpoPushChannel::class;
        }

        return $channels;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'message',
            'title' => $this->message->sender->name,
            'body' => Str::limit($this->message->body, 120),
            'conversation_id' => $this->message->conversation_id,
            'message_id' => $this->message->id,
            'user_id' => $this->message->sender_id,
        ];
    }

    public function toExpo(object $notifiable): array
    {
        $data = $this->toArray($notifiable);
        // With previews off, the lock screen shows neither who wrote nor what they said.
        $previews = $notifiable->notificationPreferences()['previews'];

        return [
            'title' => $previews ? $data['title'] : 'Frinder',
            'body' => $previews ? $data['body'] : 'You have a new message.',
            'channel' => 'messages',
            'data' => ['kind' => 'message', 'conversation_id' => $data['conversation_id'], 'message_id' => $data['message_id']],
        ];
    }
}
