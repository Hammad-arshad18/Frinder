<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Admin-only view of a report. */
class ReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reason' => $this->reason,
            'details' => $this->details,
            'status' => $this->status,
            'reporter_id' => $this->reporter_id,
            'reported' => $this->whenLoaded('reported', fn () => [
                'id' => $this->reported->id,
                'name' => $this->reported->name,
                'email' => $this->reported->email,
                'account_status' => $this->reported->account_status,
                'deleted' => $this->reported->trashed(),
            ]),
            'photo' => $this->whenLoaded('photo', fn () => $this->photo ? [
                'id' => $this->photo->id,
                'url' => $this->photo->urlFor('medium'),
                'status' => $this->photo->status,
            ] : null),
            'message' => $this->whenLoaded('message', fn () => $this->message ? [
                'id' => $this->message->id,
                'body' => $this->message->body,
            ] : null),
            'evidence' => $this->evidence,
            'resolved_by' => $this->resolved_by,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
