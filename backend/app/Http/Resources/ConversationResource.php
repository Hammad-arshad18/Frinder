<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'match_id' => $this->match_id,
            'user' => new UserResource($this->whenLoaded('otherUser')),
            'last_message' => $this->whenLoaded('latestMessage', fn () => $this->latestMessage
                ? (new MessageResource($this->latestMessage))->hideReceipt($this->relationLoaded('otherUser') && ! $this->otherUser->sharesReadReceipts())
                : null),
            'last_message_at' => $this->last_message_at?->toIso8601String(),
            'unread_count' => (int) ($this->unread_count ?? 0),
            'matched_at' => $this->match?->created_at?->toIso8601String(),
        ];
    }
}
