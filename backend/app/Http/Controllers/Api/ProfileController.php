<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Jobs\EvaluateTrust;
use App\Models\User;
use App\Services\ContentFilter;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProfileController extends Controller
{
    public function show(Request $request): UserResource
    {
        return new UserResource($request->user()->load('photos'));
    }

    public function update(Request $request): UserResource
    {
        $user = $request->user();

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:60'],
            'bio' => ['sometimes', 'nullable', 'string', 'max:500'],
            'city' => ['sometimes', 'nullable', 'string', 'max:80'],
            'job_title' => ['sometimes', 'nullable', 'string', 'max:80'],
            'birthdate' => ['sometimes', 'date', 'before:-18 years', 'after:-100 years'],
            'gender' => ['sometimes', Rule::in(User::GENDERS)],
            'interested_in' => ['sometimes', Rule::in(User::PREFERENCES)],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'locale' => ['sometimes', 'string', 'max:8'],
            'relationship_goal' => ['sometimes', 'nullable', Rule::in(User::RELATIONSHIP_GOALS)],
            'height_cm' => ['sometimes', 'nullable', 'integer', 'between:'.User::HEIGHT_MIN_CM.','.User::HEIGHT_MAX_CM],
            'paused' => ['sometimes', 'boolean'],

            'max_distance_km' => ['sometimes', 'integer', 'between:1,500'],
            'age_min' => ['sometimes', 'integer', 'between:18,99'],
            'age_max' => ['sometimes', 'integer', 'between:18,99'],

            'interests' => ['sometimes', 'array', 'max:'.User::MAX_INTERESTS],
            'interests.*' => ['string', 'distinct', 'max:30'],
            'prompts' => ['sometimes', 'array', 'max:'.User::MAX_PROMPTS],
            'prompts.*.question' => ['required', 'string', 'max:120'],
            'prompts.*.answer' => ['required', 'string', 'max:300'],

            'notifications' => ['sometimes', 'array'],
            'notifications.matches' => ['sometimes', 'boolean'],
            'notifications.messages' => ['sometimes', 'boolean'],
            'notifications.quiet_hours_start' => ['sometimes', 'nullable', 'integer', 'between:0,23'],
            'notifications.quiet_hours_end' => ['sometimes', 'nullable', 'integer', 'between:0,23'],
            'notifications.previews' => ['sometimes', 'boolean'],

            // Optional deck filters. Send only the keys that change; null / [] / false clears one.
            'filters' => ['sometimes', 'array'],
            'filters.goals' => ['sometimes', 'array', 'max:'.count(User::RELATIONSHIP_GOALS)],
            'filters.goals.*' => ['string', 'distinct', Rule::in(User::RELATIONSHIP_GOALS)],
            'filters.height_min' => ['sometimes', 'nullable', 'integer', 'between:'.User::HEIGHT_MIN_CM.','.User::HEIGHT_MAX_CM],
            'filters.height_max' => ['sometimes', 'nullable', 'integer', 'between:'.User::HEIGHT_MIN_CM.','.User::HEIGHT_MAX_CM],
            'filters.interests' => ['sometimes', 'array', 'max:'.User::MAX_FILTER_INTERESTS],
            'filters.interests.*' => ['string', 'distinct', 'max:30'],
            'filters.active_recently' => ['sometimes', 'boolean'],
            'filters.has_bio' => ['sometimes', 'boolean'],
            'filters.min_photos' => ['sometimes', 'integer', 'between:0,'.User::MAX_FILTER_PHOTOS],

            'privacy' => ['sometimes', 'array'],
            'privacy.hide_distance' => ['sometimes', 'boolean'],
            'privacy.hide_age' => ['sometimes', 'boolean'],
            'privacy.hide_activity' => ['sometimes', 'boolean'],
            'privacy.read_receipts' => ['sometimes', 'boolean'],
            'privacy.incognito' => ['sometimes', 'boolean'],
        ], [
            'birthdate.before' => 'You must be 18 or older to use Frinder.',
        ]);

        $this->rejectContactDetails($data);

        $min = $data['age_min'] ?? $user->age_min;
        $max = $data['age_max'] ?? $user->age_max;
        if ($min > $max) {
            $data['age_max'] = $min;
            $data['age_min'] = $max;
        }

        if (array_key_exists('notifications', $data)) {
            $data['notification_prefs'] = array_merge($user->notificationPreferences(), $data['notifications']);
            unset($data['notifications']);
        }

        if (array_key_exists('filters', $data)) {
            $user->discovery_filters = $this->mergeFilters($user->discoveryFilters(), $data['filters']);
            unset($data['filters']);
        }

        if (array_key_exists('privacy', $data)) {
            if (array_key_exists('incognito', $data['privacy'])) {
                $user->incognito = (bool) $data['privacy']['incognito'];
            }

            $user->privacy_prefs = array_merge(
                $user->privacyPreferences(),
                array_intersect_key($data['privacy'], User::DEFAULT_PRIVACY_PREFS),
            );
            unset($data['privacy']);
        }

        if (isset($data['prompts'])) {
            $data['prompts'] = array_values(array_map(
                fn ($p) => ['question' => trim($p['question']), 'answer' => trim($p['answer'])],
                $data['prompts'],
            ));
        }

        if (isset($data['interests'])) {
            $data['interests'] = array_values(array_unique(array_map('trim', $data['interests'])));
        }

        // Pausing hides the profile from other people's decks and likes lists; chats keep working.
        if (array_key_exists('paused', $data)) {
            if ($data['paused'] && $user->paused_at === null) {
                $user->paused_at = now();
            } elseif (! $data['paused']) {
                $user->paused_at = null;
            }
            unset($data['paused']);
        }

        $user->fill($data)->save();

        if ($user->wasChanged(['bio', 'prompts', 'job_title'])) {
            EvaluateTrust::soon($user->id);
        }

        return new UserResource($user->load('photos'));
    }

    /**
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function mergeFilters(array $current, array $changes): array
    {
        $filters = array_merge($current, array_intersect_key($changes, User::DEFAULT_DISCOVERY_FILTERS));

        $filters['goals'] = array_values(array_unique($filters['goals'] ?? []));
        $filters['interests'] = array_values(array_unique(array_map('trim', $filters['interests'] ?? [])));

        // A reversed height range is swapped, the same way the age range is.
        if ($filters['height_min'] !== null && $filters['height_max'] !== null && $filters['height_min'] > $filters['height_max']) {
            [$filters['height_min'], $filters['height_max']] = [$filters['height_max'], $filters['height_min']];
        }

        return $filters;
    }

    /**
     * Profiles are public: links, emails, phone numbers and wallet addresses on them are how
     * scammers move people off the app (and how scrapers harvest contacts). Share them in chat.
     */
    private function rejectContactDetails(array $data): void
    {
        $filter = app(ContentFilter::class);
        $message = 'Keep links and contact details off your profile. You can share them in chat once you trust someone.';
        $errors = [];

        foreach (['bio', 'job_title'] as $field) {
            if (filled($data[$field] ?? null) && $filter->profileProblems($data[$field])) {
                $errors[$field] = [$message];
            }
        }

        foreach ($data['prompts'] ?? [] as $i => $prompt) {
            if ($filter->profileProblems($prompt['answer'] ?? '')) {
                $errors["prompts.{$i}.answer"] = [$message];
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * POST /profile/location — the app sends device coordinates; we store them rounded to
     * 3 decimals (~100 m) and never return them to anyone else.
     */
    public function updateLocation(Request $request): UserResource
    {
        $data = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'city' => ['sometimes', 'nullable', 'string', 'max:80'],
        ]);

        $user = $request->user();

        $user->forceFill([
            'latitude' => round((float) $data['latitude'], 3),
            'longitude' => round((float) $data['longitude'], 3),
            'location_updated_at' => now(),
        ]);

        if (! empty($data['city'])) {
            $user->city = $data['city'];
        }

        $user->save();

        return new UserResource($user->load('photos'));
    }
}
