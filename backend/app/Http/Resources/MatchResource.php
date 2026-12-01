<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MatchResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $conversation = $this->relationLoaded('conversation') ? $this->conversation : null;
        $last = $conversation?->relationLoaded('latestMessage') ? $conversation->latestMessage : null;

        return [
            'id' => $this->id,
            'user' => new UserResource($this->whenLoaded('otherUser')),
            'matched_at' => $this->created_at?->toIso8601String(),
            'conversation_id' => $conversation?->id,
            'last_message' => $last
                ? (new MessageResource($last))->hideReceipt($this->relationLoaded('otherUser') && ! $this->otherUser->sharesReadReceipts())
                : null,
            'unread_count' => (int) ($conversation->unread_count ?? 0),
        ];
    }
}
