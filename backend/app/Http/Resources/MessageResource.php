<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MessageResource extends JsonResource
{
    private bool $receiptHidden = false;

    /** Hide "Seen" on the viewer's own messages because the other person turned read receipts off. */
    public function hideReceipt(bool $hidden = true): static
    {
        $this->receiptHidden = $hidden;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $mine = $request->user()?->id === $this->sender_id;
        // Read receipts are reciprocal: either person turning them off hides "Seen" for both.
        $receiptHidden = $mine && ($this->receiptHidden || ! ($request->user()?->sharesReadReceipts() ?? true));

        return [
            'id' => $this->id,
            'conversation_id' => $this->conversation_id,
            'sender_id' => $this->sender_id,
            'is_mine' => $request->user()?->id === $this->sender_id,
            'body' => $this->body,
            'client_id' => $this->when($request->user()?->id === $this->sender_id, $this->client_id),
            'reaction' => $this->reaction,
            // Only the recipient is warned; the sender got their own warning when sending.
            'safety_notice' => $request->user()?->id === $this->sender_id ? null : $this->resource->safetyNotice(),
            'read_at' => $receiptHidden ? null : $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
