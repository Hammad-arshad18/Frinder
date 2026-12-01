<?php

namespace App\Services;

use App\Models\Swipe;
use App\Models\User;
use App\Models\UserSignal;
use Illuminate\Support\Collection;

/**
 * Reciprocal match scoring: rank people by how likely it is that you BOTH say yes, and that
 * the conversation then actually happens.
 *
 *   p(you like them)   learned from your swipes, plus shared interests, goals, distance, profile quality
 *   p(they like you)   the same model from their side, using THEIR swipe history; 1.0 if they already did
 *   mutual             harmonic mean of the two, so a one-sided fit can't score well
 *   responsiveness     recently active, answers most messages, answers quickly
 *   final              mutual × responsiveness, damped for people with a pile of unanswered likes,
 *                      nudged up for newcomers (so they get seen) and down for risky accounts
 *   chemistry          × up to ±35% for how well the two chat styles go together (see Chemistry);
 *                      no effect until a trained model has passed its backtest
 *
 * Every number here is a hand-set starting point. `php artisan frinder:evaluate-matching`
 * measures how well the predictions hold up against real swipes, so they can be tuned with data.
 */
class MatchScorer
{
    /** Relationship goals on a line from "long-term" to "short-term"; neighbours are compatible. */
    private const GOAL_AXIS = ['long_term' => 0, 'long_term_open' => 1, 'short_term_open' => 2, 'short_term' => 3];

    private const GOAL_PHRASES = [
        'long_term' => 'You both want a long-term relationship',
        'long_term_open' => 'You\'re both open to something long-term',
        'short_term_open' => 'You\'re both open to something casual',
        'short_term' => 'You both want something casual',
        'friends' => 'You\'re both here to make friends',
        'figuring_out' => 'You\'re both still figuring it out',
    ];

    public const TIER_GREAT = 0.7;

    public const TIER_GOOD = 0.6;

    public function __construct(private MatchSignals $signals, private Chemistry $chemistry) {}

    /**
     * Scores candidates for one viewer. Each user gets `discovery_score` (for ordering) and
     * `match_insight` (what the app shows: tier, reasons, whether they already like you).
     *
     * Expects `distance_km`, `super_liked_you` and the `photos` relation to be set on each candidate.
     *
     * @param  Collection<int, User>  $candidates
     * @return Collection<int, User>
     */
    public function score(User $me, Collection $candidates): Collection
    {
        if ($candidates->isEmpty()) {
            return $candidates;
        }

        $ids = $candidates->pluck('id');
        $mine = $this->signals->forViewer($me);
        $theirs = $this->signals->forMany($ids);

        $likedMe = Swipe::query()
            ->where('swiped_id', $me->id)
            ->whereIn('swiper_id', $ids)
            ->whereIn('type', Swipe::POSITIVE)
            ->pluck('swiper_id')
            ->flip();

        $inbox = $this->pendingLikes($ids);

        if (! $me->relationLoaded('photos')) {
            $me->load('approvedPhotos');
            $me->setRelation('photos', $me->approvedPhotos);
        }

        return $candidates->each(function (User $them) use ($me, $mine, $theirs, $likedMe, $inbox) {
            $signal = $theirs->get($them->id);
            $likesYou = $likedMe->has($them->id);

            $pMe = $this->likeProbability($me, $mine->taste ?? [], $them, $them->distance_km);
            $pThem = $likesYou ? 1.0 : $this->likeProbability($them, $signal?->taste ?? [], $me, $them->distance_km);
            $mutual = 2 * $pMe * $pThem / max(0.0001, $pMe + $pThem);

            $responsive = $this->responsiveness($them, $signal);
            // Someone who already liked you doesn't need to notice you; everyone else does.
            $attention = $likesYou ? 1.0 : 1 / (1 + ($inbox[$them->id] ?? 0) / 40);
            $newcomer = $them->created_at && $them->created_at->gt(now()->subDays(3)) ? 1.15 : 1.0;
            $trust = $them->risk_score >= TrustService::WATCH ? 0.5 : 1.0;

            // Do their chat styles go together? 0.0 (no effect) unless a model has proved itself.
            $chemistry = $this->chemistry->delta($me, $mine, $them, $signal);

            $score = 100 * $mutual * (0.55 + 0.45 * $responsive) * $attention * $newcomer * $trust * exp($chemistry);

            if ($them->super_liked_you) {
                $score += 1000; // priority delivery is what a super like means
            }

            $them->discovery_score = round($score, 4);
            $them->match_insight = [
                'score' => (int) round($mutual * 100),
                'tier' => $mutual >= self::TIER_GREAT ? 'great' : ($mutual >= self::TIER_GOOD ? 'good' : null),
                'likes_you' => $likesYou,
                'reasons' => $this->reasons($me, $mine, $them, $signal, $pMe, $chemistry),
            ];
        });
    }

    /** Insight for a single profile (the full profile screen). */
    public function insightFor(User $me, User $them): array
    {
        $them->distance_km ??= $me->distanceTo($them);
        $them->super_liked_you ??= false;

        return $this->score($me, collect([$them]))->first()->match_insight;
    }

    /**
     * How likely `$from` is to like `$to`, as a probability.
     *
     * @param  array<string, mixed>  $taste  `$from`'s learned taste (empty for someone new)
     */
    public function likeProbability(User $from, array $taste, User $to, ?int $distanceKm): float
    {
        $rate = min(0.95, max(0.05, $taste['like_rate'] ?? MatchSignals::PRIOR_LIKE_RATE));
        $logit = log($rate / (1 - $rate));

        // How much to trust what we learned: full weight after ~15 likes.
        $confidence = min(1, ($taste['likes'] ?? 0) / 15);

        if (($age = $taste['age'] ?? null) && $to->age) {
            $z = ($to->age - $age['mean']) / max(2.5, $age['sd']);
            $logit += $confidence * max(-2, 0.5 - 0.5 * $z * $z);
        }

        $learned = 0.0;
        foreach ($to->interests ?? [] as $interest) {
            $learned += $taste['interests'][$interest] ?? 0;
        }
        if ($to->relationship_goal) {
            $learned += $taste['goals'][$to->relationship_goal] ?? 0;
        }
        $logit += max(-1.5, min(1.5, $learned));

        // People tend to like people like them, learned or not.
        $logit += 0.22 * min(4, $this->shared($from, $to)->count());
        $logit += $this->goalFit($from->relationship_goal, $to->relationship_goal);

        $logit += $distanceKm === null
            ? -0.2
            : -0.8 * min(1, $distanceKm / max(5, $from->max_distance_km ?: 80));

        $photos = $to->relationLoaded('photos') ? $to->photos->count() : 1;
        $logit += match (true) {
            $photos === 0 => -1.2,
            $photos === 1 => -0.3,
            $photos >= 3 => 0.15,
            default => 0,
        };

        $logit += 0.6 * ($to->profile_completeness / 100 - 0.5);

        return 1 / (1 + exp(-$logit));
    }

    /** 0-1: recently active, answers most first messages, answers fast. */
    public function responsiveness(User $user, ?UserSignal $signal): float
    {
        // Whole hours keep the score stable between page requests.
        $hours = $user->last_active_at ? floor($user->last_active_at->diffInHours(now(), true)) : null;
        $activity = $hours === null ? 0.15 : max(0.15, exp(-$hours / 72));

        $reply = $signal?->reply_rate ?? 0.6;
        $speed = $signal?->reply_minutes === null ? 0.5 : 1 / (1 + $signal->reply_minutes / 240);

        return 0.5 * $activity + 0.35 * $reply + 0.15 * $speed;
    }

    public function goalFit(?string $a, ?string $b): float
    {
        if (! $a || ! $b) {
            return 0.0;
        }
        if ($a === $b) {
            return 0.6;
        }
        if ($a === 'figuring_out' || $b === 'figuring_out') {
            return 0.1;
        }
        if ($a === 'friends' || $b === 'friends') {
            return -0.4;
        }

        return 0.6 - 0.45 * abs(self::GOAL_AXIS[$a] - self::GOAL_AXIS[$b]);
    }

    /** @return Collection<int, string> */
    private function shared(User $a, User $b): Collection
    {
        $theirs = array_map('mb_strtolower', $b->interests ?? []);

        return collect($a->interests ?? [])
            ->filter(fn ($i) => in_array(mb_strtolower($i), $theirs, true))
            ->values();
    }

    /** Up to three plain-language reasons, strongest first. */
    private function reasons(User $me, UserSignal $mine, User $them, ?UserSignal $signal, float $pMe, float $chemistry): array
    {
        $reasons = [];

        $shared = $this->shared($me, $them);
        if ($shared->count() === 1) {
            $reasons[] = "You both like {$shared[0]}";
        } elseif ($shared->count() === 2) {
            $reasons[] = "You both like {$shared[0]} and {$shared[1]}";
        } elseif ($shared->count() > 2) {
            $more = $shared->count() - 2;
            $reasons[] = "You both like {$shared[0]}, {$shared[1]} and {$more} more";
        }

        if ($me->relationship_goal && $me->relationship_goal === $them->relationship_goal) {
            $reasons[] = self::GOAL_PHRASES[$me->relationship_goal] ?? 'You want the same thing';
        } elseif ($this->goalFit($me->relationship_goal, $them->relationship_goal) >= 0.15) {
            $reasons[] = 'You\'re looking for similar things';
        }

        // Chat style is learned from private conversations, so it is only ever described as a
        // pair ("you two"), never as a fact about them, and never for people who hide activity.
        if (config('frinder.chemistry.explain') && $chemistry >= Chemistry::EXPLAIN_AT
            && ! $me->privacyPreferences()['hide_activity'] && ! $them->privacyPreferences()['hide_activity']) {
            $reasons[] = 'Your chat styles tend to click';
        }

        if ($pMe >= 0.7 && ($mine->taste['likes'] ?? 0) >= 10) {
            $reasons[] = 'Similar to people you\'ve liked';
        }

        // Reply habits are an activity signal: not shared for people who hide their activity.
        if ($signal?->reply_rate !== null && $signal->reply_rate >= 0.75 && ! $them->privacyPreferences()['hide_activity']) {
            $reasons[] = match (true) {
                $signal->reply_minutes !== null && $signal->reply_minutes <= 60 => 'Usually replies within an hour',
                $signal->reply_minutes !== null && $signal->reply_minutes <= 240 => 'Usually replies within a few hours',
                default => 'Replies to most messages',
            };
        }

        return array_slice($reasons, 0, 3);
    }

    /**
     * Unanswered likes each candidate received in the last two weeks. Someone with 200 waiting
     * likes is unlikely to get to yours soon, so they're shown a little less.
     *
     * @return array<int, int>
     */
    private function pendingLikes(Collection $ids): array
    {
        return Swipe::query()
            ->whereIn('swipes.swiped_id', $ids)
            ->whereIn('swipes.type', Swipe::POSITIVE)
            ->where('swipes.created_at', '>=', now()->subDays(14))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('swipes as answered')
                ->whereColumn('answered.swiper_id', 'swipes.swiped_id')
                ->whereColumn('answered.swiped_id', 'swipes.swiper_id'))
            ->groupBy('swipes.swiped_id')
            ->selectRaw('swipes.swiped_id, count(*) as pending')
            ->pluck('pending', 'swipes.swiped_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }
}
