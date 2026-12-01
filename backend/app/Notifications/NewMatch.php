<?php

namespace App\Notifications;

use App\Models\MatchRecord;
use App\Models\User;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

class NewMatch extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public MatchRecord $match, public User $otherUser) {}

    public function via(object $notifiable): array
    {
        $channels = ['database'];

        if ($notifiable->notificationPreferences()['matches'] && ! $notifiable->inQuietHours()) {
            $channels[] = ExpoPushChannel::class;
        }

        return $channels;
    }

    public function toArray(object $notifiable): array
    {
        return [
            'kind' => 'match',
            'title' => "It's a match!",
            'body' => "You and {$this->otherUser->name} liked each other.",
            'match_id' => $this->match->id,
            'conversation_id' => $this->match->conversation?->id,
            'user_id' => $this->otherUser->id,
            'photo_url' => $this->otherUser->primary_photo,
        ];
    }

    public function toExpo(object $notifiable): array
    {
        $data = $this->toArray($notifiable);
        $previews = $notifiable->notificationPreferences()['previews'];

        return [
            'title' => $previews ? $data['title'] : 'Frinder',
            'body' => $previews ? $data['body'] : 'You have a new match.',
            'channel' => 'matches',
            'data' => ['kind' => 'match', 'conversation_id' => $data['conversation_id'], 'match_id' => $data['match_id']],
        ];
    }
}
