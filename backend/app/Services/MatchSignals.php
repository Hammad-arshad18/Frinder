<?php

namespace App\Services;

use App\Models\Message;
use App\Models\Swipe;
use App\Models\User;
use App\Models\UserSignal;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * Learns from what people do, not what they say they want.
 *
 * Taste: from someone's last few hundred swipes, which ages, interests and relationship goals
 * they actually say yes to. Each feature's weight is the log of how much more (or less) often
 * they like profiles that have it, smoothed towards their overall like rate so a handful of
 * swipes can't produce a strong opinion.
 *
 * Responsiveness: of the conversations where someone else wrote first, how often this person
 * answered and how quickly. That's what lets the deck favour people who will actually reply.
 */
class MatchSignals
{
    /** Swipes considered for taste. Recent behaviour matters more than last year's. */
    public const HISTORY = 300;

    /** Prior like rate for someone with no history, and how many swipes it's worth. */
    public const PRIOR_LIKE_RATE = 0.4;

    private const PRIOR_WEIGHT = 6;

    /** Recompute after this many new swipes or this many hours, whichever comes first. */
    public const STALE_AFTER_SWIPES = 10;

    public const STALE_AFTER_HOURS = 6;

    /** The viewer's own signals, refreshed inline when stale (one person, a few cheap queries). */
    public function forViewer(User $user): UserSignal
    {
        $signal = UserSignal::find($user->id);

        return $signal && ! $this->isStale($signal, $user) ? $signal : $this->refresh($user);
    }

    /** @return Collection<int, UserSignal> keyed by user id; people never computed are missing. */
    public function forMany(Collection $userIds): Collection
    {
        return UserSignal::query()->whereIn('user_id', $userIds)->get()->keyBy('user_id');
    }

    public function isStale(UserSignal $signal, User $user): bool
    {
        if (! $signal->computed_at || $signal->computed_at->lt(now()->subHours(self::STALE_AFTER_HOURS))) {
            return true;
        }

        return Swipe::where('swiper_id', $user->id)->count() - $signal->swipes_count >= self::STALE_AFTER_SWIPES;
    }

    public function refresh(User $user): UserSignal
    {
        $taste = $this->taste($user);
        $replies = $this->replyStats($user);

        return UserSignal::updateOrCreate(['user_id' => $user->id], [
            'taste' => $taste,
            'swipes_count' => Swipe::where('swiper_id', $user->id)->count(),
            'like_rate' => $taste['like_rate'],
            'reply_rate' => $replies['rate'],
            'reply_minutes' => $replies['minutes'],
            'computed_at' => now(),
        ]);
    }

    /**
     * @param  CarbonInterface|null  $before  only learn from swipes before this moment (offline evaluation)
     * @return array{n: int, likes: int, like_rate: float, age: ?array{mean: float, sd: float}, interests: array<string, float>, goals: array<string, float>}
     */
    public function taste(User $user, ?CarbonInterface $before = null): array
    {
        $swipes = Swipe::query()
            ->where('swiper_id', $user->id)
            ->when($before, fn ($q) => $q->where('updated_at', '<', $before))
            ->latest('updated_at')
            ->limit(self::HISTORY)
            ->with('swiped:id,birthdate,interests,relationship_goal')
            ->get()
            ->filter(fn (Swipe $s) => $s->swiped !== null);

        $n = $swipes->count();
        $liked = $swipes->filter(fn (Swipe $s) => in_array($s->type, Swipe::POSITIVE, true));
        $likes = $liked->count();
        $rate = ($likes + self::PRIOR_LIKE_RATE * self::PRIOR_WEIGHT) / ($n + self::PRIOR_WEIGHT);

        $ages = $liked->map(fn (Swipe $s) => $s->swiped->age)->filter()->values();
        $age = $ages->count() >= 3 ? [
            'mean' => round($ages->avg(), 2),
            'sd' => round(max(2.5, $this->stdDev($ages)), 2),
        ] : null;

        return [
            'n' => $n,
            'likes' => $likes,
            'like_rate' => round($rate, 4),
            'age' => $age,
            'interests' => $this->lift($swipes, $rate, fn (User $u) => $u->interests ?? [], 40),
            'goals' => $this->lift($swipes, $rate, fn (User $u) => array_filter([$u->relationship_goal]), 6),
        ];
    }

    /**
     * Of conversations where the other person wrote first in the last 90 days: how often this
     * person answered, and the median minutes until they did.
     *
     * @return array{rate: ?float, minutes: ?int, n: int}
     */
    public function replyStats(User $user): array
    {
        $conversationIds = $user->matches()
            ->where('matches.created_at', '>=', now()->subDays(90))
            ->join('conversations', 'conversations.match_id', '=', 'matches.id')
            ->latest('matches.created_at')
            ->limit(50)
            ->pluck('conversations.id');

        if ($conversationIds->isEmpty()) {
            return ['rate' => null, 'minutes' => null, 'n' => 0];
        }

        $messages = Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->orderBy('conversation_id')
            ->orderBy('id')
            ->get(['conversation_id', 'sender_id', 'created_at'])
            ->groupBy('conversation_id');

        $asked = 0;
        $answered = 0;
        $delays = [];

        foreach ($messages as $thread) {
            $theirFirst = $thread->first(fn ($m) => $m->sender_id !== $user->id);
            if (! $theirFirst) {
                continue;
            }

            $asked++;
            $reply = $thread->first(fn ($m) => $m->sender_id === $user->id && $m->created_at->gte($theirFirst->created_at));

            if ($reply) {
                $answered++;
                $delays[] = $theirFirst->created_at->diffInMinutes($reply->created_at, true);
            }
        }

        if ($asked === 0) {
            return ['rate' => null, 'minutes' => null, 'n' => 0];
        }

        sort($delays);

        return [
            // Smoothed towards 60% so one ignored message doesn't brand someone as unresponsive.
            'rate' => round(($answered + 1.2) / ($asked + 2), 4),
            'minutes' => $delays ? (int) round($delays[intdiv(count($delays), 2)]) : null,
            'n' => $asked,
        ];
    }

    /**
     * Log-lift per feature value: log(smoothed like rate when the profile has it / overall rate),
     * clipped to ±1. Only the strongest `$keep` opinions are stored.
     *
     * @param  Collection<int, Swipe>  $swipes
     * @param  callable(User): array<int, string>  $values
     * @return array<string, float>
     */
    private function lift(Collection $swipes, float $baseRate, callable $values, int $keep): array
    {
        $seen = [];
        $liked = [];

        foreach ($swipes as $swipe) {
            $positive = in_array($swipe->type, Swipe::POSITIVE, true);
            foreach (array_unique($values($swipe->swiped)) as $value) {
                $seen[$value] = ($seen[$value] ?? 0) + 1;
                $liked[$value] = ($liked[$value] ?? 0) + ($positive ? 1 : 0);
            }
        }

        $weights = [];
        foreach ($seen as $value => $count) {
            if ($count < 2) {
                continue;
            }
            $smoothed = ($liked[$value] + $baseRate * self::PRIOR_WEIGHT) / ($count + self::PRIOR_WEIGHT);
            $weights[$value] = round(max(-1, min(1, log(max(0.01, $smoothed) / max(0.01, $baseRate)))), 3);
        }

        uasort($weights, fn ($a, $b) => abs($b) <=> abs($a));

        return array_slice(array_filter($weights, fn ($w) => abs($w) >= 0.05), 0, $keep, true);
    }

    private function stdDev(Collection $values): float
    {
        $mean = $values->avg();

        return sqrt($values->map(fn ($v) => ($v - $mean) ** 2)->avg());
    }
}
