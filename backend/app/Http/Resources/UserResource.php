<?php

namespace App\Http\Resources;

use App\Models\Photo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Public profile shape. Contract rule: shipped keys never change meaning; new keys are additive.
 * Private fields (email, preferences, status) are only included for the account owner.
 * Exact coordinates are never serialised — other people only ever see `distance_km`.
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $isSelf = $viewer?->id === $this->id;

        // Other people only see approved photos.
        $photos = $this->whenLoaded('photos', fn () => $isSelf
            ? $this->photos
            : $this->photos->where('status', Photo::STATUS_APPROVED)->values());

        // What this person chose to keep to themselves. Their own view is never affected.
        $privacy = $this->privacyPreferences();
        $hide = fn (string $key) => ! $isSelf && $privacy[$key];

        return [
            'id' => $this->id,
            'name' => $this->name,
            'age' => $hide('hide_age') ? null : $this->age,
            'gender' => $this->gender,
            'interested_in' => $this->interested_in,
            'bio' => $this->bio,
            'city' => $this->city,
            'job_title' => $this->job_title,
            'relationship_goal' => $this->relationship_goal,
            'height_cm' => $this->height_cm,
            'photo_url' => $this->primary_photo,
            'photos' => $this->whenLoaded('photos', fn () => $photos->map(fn (Photo $p) => $p->urlFor('full'))->values()),
            'photo_items' => $this->whenLoaded('photos', fn () => PhotoResource::collection($photos)),
            'interests' => $this->interests ?? [],
            'prompts' => $this->prompts ?? [],
            'distance_km' => $this->when(! $isSelf, fn () => $hide('hide_distance')
                ? null
                : ($this->distance_km ?? ($viewer ? $viewer->distanceTo($this->resource) : null))),
            'super_liked_you' => $this->when(! $isSelf && isset($this->super_liked_you), fn () => (bool) $this->super_liked_you),
            // Why this person might be a good match for the viewer (discovery deck and profile detail).
            'match' => $this->when(! $isSelf && isset($this->match_insight), fn () => $this->match_insight),
            'recently_active' => ! $hide('hide_activity') && $this->last_active_at !== null && $this->last_active_at->gt(now()->subDay()),
            'created_at' => $this->created_at?->toIso8601String(),

            // Owner-only
            'email' => $this->when($isSelf, $this->email),
            'email_verified' => $this->when($isSelf, fn () => $this->hasVerifiedEmail()),
            'birthdate' => $this->when($isSelf, fn () => $this->birthdate?->toDateString()),
            'account_status' => $this->when($isSelf, fn () => $this->account_status === 'shadowbanned' ? 'active' : $this->account_status),
            'status_reason' => $this->when($isSelf && in_array($this->account_status, ['suspended', 'banned'], true), $this->status_reason),
            'is_admin' => $this->when($isSelf, fn () => (bool) $this->is_admin),
            'profile_completeness' => $this->when($isSelf, fn () => $this->profile_completeness),
            'has_location' => $this->when($isSelf, fn () => $this->latitude !== null),
            'paused' => $this->when($isSelf, fn () => $this->paused_at !== null),
            'privacy' => $this->when($isSelf, fn () => [...$privacy, 'incognito' => (bool) $this->incognito]),
            'password_changed_at' => $this->when($isSelf, fn () => $this->password_changed_at?->toIso8601String()),
            'preferences' => $this->when($isSelf, fn () => [
                'max_distance_km' => $this->max_distance_km,
                'age_min' => $this->age_min,
                'age_max' => $this->age_max,
                'filters' => $this->discoveryFilters(),
                'notifications' => $this->notificationPreferences(),
                'timezone' => $this->timezone,
                'locale' => $this->locale,
            ]),
        ];
    }
}
