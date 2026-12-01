<?php

namespace App\Services;

use App\Models\Swipe;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Builds the swipe deck.
 *
 * Hard filters (SQL): discoverable accounts (visible, verified, unpaused, not risk-limited), not me,
 * not already swiped, not someone who already passed on me, no block either way, mutual gender
 * preference, mutual age range, rough distance bounding box, incognito (only shown to people they
 * liked), then my own optional filters (goals, height, interests, recent activity, bio, photos).
 * Ranking (PHP): MatchScorer's reciprocal score. Everyone who already liked me is always in the
 * candidate pool, so a like from me can turn into a match straight away.
 *
 * Pagination is a keyset cursor over (score DESC, id ASC). Swiped people drop out of the
 * pool on the next request anyway, so the cursor only has to stop duplicates inside a session.
 */
class DiscoveryService
{
    public function __construct(private MatchScorer $scorer) {}

    /**
     * @return array{items: Collection<int, User>, next_cursor: ?string}
     */
    public function deck(User $me, ?string $cursor = null, ?int $limit = null): array
    {
        $limit = max(1, min($limit ?? config('frinder.discovery.page_size'), 50));
        $pool = (int) config('frinder.discovery.candidate_pool');

        $likers = Swipe::query()
            ->where('swiped_id', $me->id)
            ->whereIn('type', Swipe::POSITIVE)
            ->latest('updated_at')
            ->limit(200)
            ->pluck('type', 'swiper_id');
        $superLikerIds = $likers->filter(fn ($type) => $type === Swipe::SUPER_LIKE)->keys();

        $base = $this->baseQuery($me);

        $candidates = (clone $base)
            ->orderByDesc('last_active_at')
            ->limit($pool)
            ->get();

        // People who already liked me are always considered, however long since they were active.
        if ($likers->isNotEmpty()) {
            $candidates = $candidates
                ->merge((clone $base)->whereIn('users.id', $likers->keys())->get())
                ->unique('id');
        }

        $candidates->load('approvedPhotos');

        $candidates = $candidates
            ->each(function (User $user) use ($me, $superLikerIds) {
                $user->setRelation('photos', $user->approvedPhotos);
                $user->distance_km = $me->distanceTo($user);
                $user->super_liked_you = $superLikerIds->contains($user->id);
            })
            // Exact radius check (the SQL box is a square; this trims its corners).
            ->filter(fn (User $u) => $u->distance_km === null || $me->latitude === null || $u->distance_km <= $me->max_distance_km)
            ->values();

        $ranked = $this->scorer->score($me, $candidates)
            ->sort(fn (User $a, User $b) => [$b->discovery_score, $a->id] <=> [$a->discovery_score, $b->id])
            ->values();

        if ($after = $this->decodeCursor($cursor)) {
            [$afterScore, $afterId] = $after;
            $ranked = $ranked->filter(fn (User $u) => $u->discovery_score < $afterScore
                || ($u->discovery_score == $afterScore && $u->id > $afterId))->values();
        }

        $page = $ranked->take($limit)->values();
        $last = $page->last();

        return [
            'items' => $page,
            'next_cursor' => $ranked->count() > $limit && $last
                ? $this->encodeCursor($last->discovery_score, $last->id)
                : null,
        ];
    }

    public function baseQuery(User $me): Builder
    {
        $myAge = $me->age;

        $query = User::query()
            ->discoverable() // visible, verified, not paused
            ->whereKeyNot($me->id)
            // Incognito people are only shown to someone they have already liked.
            ->where(fn ($q) => $q
                ->where('users.incognito', false)
                ->orWhereExists(fn ($q) => $q->selectRaw('1')
                    ->from('swipes as liked_me')
                    ->whereColumn('liked_me.swiper_id', 'users.id')
                    ->where('liked_me.swiped_id', $me->id)
                    ->whereIn('liked_me.type', Swipe::POSITIVE)))
            ->whereNotNull('birthdate')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('swipes')
                ->whereColumn('swipes.swiped_id', 'users.id')
                ->where('swipes.swiper_id', $me->id))
            // Someone who already passed on me can't become a match; showing them wastes a swipe.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('swipes as theirs')
                ->whereColumn('theirs.swiper_id', 'users.id')
                ->where('theirs.swiped_id', $me->id)
                ->where('theirs.type', Swipe::PASS))
            ->whereNotIn('users.id', $me->blockedUserIds())
            // My age range for them…
            ->whereDate('birthdate', '<=', now()->subYears(max(18, $me->age_min))->toDateString())
            ->whereDate('birthdate', '>', now()->subYears($me->age_max + 1)->toDateString())
            // …and their age range for me.
            ->when($myAge, fn ($q) => $q->where('age_min', '<=', $myAge)->where('age_max', '>=', $myAge))
            ->when(
                $me->interested_in && $me->interested_in !== 'everyone',
                fn ($q) => $q->where('gender', $me->interested_in)
            )
            ->when(
                $me->gender,
                fn ($q) => $q->where(fn ($q) => $q
                    ->whereNull('interested_in')
                    ->orWhere('interested_in', 'everyone')
                    ->orWhere('interested_in', $me->gender))
            )
            ->when($me->latitude !== null, function ($q) use ($me) {
                [$minLat, $maxLat, $minLng, $maxLng] = $this->boundingBox($me->latitude, $me->longitude, $me->max_distance_km);

                // People who haven't shared a location are kept (ranked lower) so new users aren't invisible.
                $q->where(fn ($q) => $q->whereNull('latitude')->orWhere(fn ($q) => $q
                    ->whereBetween('latitude', [$minLat, $maxLat])
                    ->whereBetween('longitude', [$minLng, $maxLng])));
            });

        return $this->applyFilters($query, $me->discoveryFilters());
    }

    /**
     * The optional filters from the Discovery screen. They only narrow my own deck: nobody is told
     * they were filtered out, and the Likes list ignores them. Someone who left a field blank
     * (no height, no goal) doesn't pass a filter on that field.
     *
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): Builder
    {
        $goals = array_values(array_intersect((array) $filters['goals'], User::RELATIONSHIP_GOALS));
        $interests = array_slice(array_values(array_filter((array) $filters['interests'], 'is_string')), 0, User::MAX_FILTER_INTERESTS);
        $heightMin = $filters['height_min'];
        $heightMax = $filters['height_max'];
        $minPhotos = min((int) $filters['min_photos'], User::MAX_FILTER_PHOTOS);

        return $query
            ->when($goals, fn ($q) => $q->whereIn('users.relationship_goal', $goals))
            ->when($heightMin !== null, fn ($q) => $q->where('users.height_cm', '>=', (int) $heightMin))
            ->when($heightMax !== null, fn ($q) => $q->where('users.height_cm', '<=', (int) $heightMax))
            // Any one of the chosen interests is enough.
            ->when($interests, fn ($q) => $q->where(function ($q) use ($interests) {
                foreach ($interests as $interest) {
                    $q->orWhereJsonContains('users.interests', $interest);
                }
            }))
            ->when($filters['active_recently'], fn ($q) => $q
                ->where('users.last_active_at', '>=', now()->subDays(User::ACTIVE_RECENTLY_DAYS)))
            ->when($filters['has_bio'], fn ($q) => $q->whereNotNull('users.bio')->where('users.bio', '!=', ''))
            ->when($minPhotos > 0, fn ($q) => $q->has('approvedPhotos', '>=', $minPhotos));
    }

    /** @return array{float, float, float, float} */
    private function boundingBox(float $lat, float $lng, int $km): array
    {
        $dLat = $km / 111.0;
        $dLng = $km / max(0.01, 111.0 * cos(deg2rad($lat)));

        return [$lat - $dLat, $lat + $dLat, $lng - $dLng, $lng + $dLng];
    }

    private function encodeCursor(float $score, int $id): string
    {
        return rtrim(strtr(base64_encode(json_encode([$score, $id])), '+/', '-_'), '=');
    }

    /** @return array{float, int}|null */
    private function decodeCursor(?string $cursor): ?array
    {
        if (! $cursor) {
            return null;
        }

        $decoded = json_decode((string) base64_decode(strtr($cursor, '-_', '+/')), true);

        return is_array($decoded) && count($decoded) === 2 && is_numeric($decoded[0]) && is_int($decoded[1])
            ? [(float) $decoded[0], $decoded[1]]
            : null;
    }
}
