<?php

namespace App\Services;

use App\Models\Swipe;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * "Likes you": positive swipes on me that I haven't answered yet.
 *
 * Excludes anyone I already swiped on or matched with, blocks in either direction, and likers
 * other people can't see right now (not active, shadowbanned, unverified, paused or deleted).
 * The same query drives GET /likes, the `likes` badge count and whether `like.received` is sent,
 * so the three always agree.
 */
class LikesService
{
    public const LIMIT = 60;

    /** @return Builder<Swipe> */
    public function query(User $me): Builder
    {
        return Swipe::query()
            ->where('swipes.swiped_id', $me->id)
            ->whereIn('swipes.type', Swipe::POSITIVE)
            ->whereNotIn('swipes.swiper_id', $me->blockedUserIds())
            ->whereHas('swiper', fn ($q) => $q->discoverable())
            // Not answered yet…
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('swipes as mine')
                ->where('mine.swiper_id', $me->id)
                ->whereColumn('mine.swiped_id', 'swipes.swiper_id'))
            // …and not already a match.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('matches')
                ->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('matches.user_one_id', $me->id)->whereColumn('matches.user_two_id', 'swipes.swiper_id'))
                    ->orWhere(fn ($q) => $q->where('matches.user_two_id', $me->id)->whereColumn('matches.user_one_id', 'swipes.swiper_id'))));
    }

    public function count(User $me): int
    {
        return $this->query($me)->count();
    }

    /**
     * Super likes first, then the most recent like.
     *
     * @return Collection<int, Swipe>
     */
    public function list(User $me, int $limit = self::LIMIT): Collection
    {
        return $this->query($me)
            ->with('swiper.approvedPhotos')
            ->orderByRaw('CASE WHEN swipes.type = ? THEN 0 ELSE 1 END', [Swipe::SUPER_LIKE])
            ->orderByDesc('swipes.updated_at')
            ->orderByDesc('swipes.id')
            ->limit($limit)
            ->get();
    }

    /** Would `$liker` currently show up in `$me`'s likes list? */
    public function isListed(User $me, User $liker): bool
    {
        return $this->query($me)->where('swipes.swiper_id', $liker->id)->exists();
    }
}
