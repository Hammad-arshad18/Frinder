<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PhotoResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $isOwner = $request->user()?->id === $this->user_id;

        return [
            'id' => $this->id,
            'url' => $this->urlFor('full'),
            'medium_url' => $this->urlFor('medium'),
            'thumb_url' => $this->urlFor('thumb'),
            'width' => $this->width,
            'height' => $this->height,
            'placeholder_color' => $this->placeholder_color,
            'position' => $this->position,
            'status' => $this->when($isOwner, $this->status),
            'rejection_reason' => $this->when($isOwner && $this->status === 'rejected', $this->rejection_reason),
        ];
    }
}
