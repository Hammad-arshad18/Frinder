<?php

namespace App\Services;

use App\Models\MatchOutcome;
use App\Models\MatchRecord;
use App\Models\Message;
use App\Models\Swipe;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * How well matching is working, in two ways:
 *
 * live()      what actually happened: of the likes people sent, how many became matches, and of
 *             the matches, how many turned into a real two-way conversation (the "connected" rate).
 * backtest()  how well MatchScorer predicts swipes it hasn't seen: learn from the older swipes,
 *             predict the newest ones, and score the predictions (AUC: 0.5 is a coin flip, 1.0 is perfect).
 * chemistryBacktest()  the same idea for conversation chemistry: does it predict which newer
 *             matches became real conversations, beyond what each person's own habits explain?
 */
class MatchingMetrics
{
    public function __construct(
        private MatchSignals $signals,
        private MatchScorer $scorer,
        private Chemistry $chemistry,
        private ConversationOutcomes $outcomes,
    ) {}

    /** @return array<string, int|float|null> */
    public function live(int $days = 30): array
    {
        $since = now()->subDays($days);

        $likes = Swipe::query()->whereIn('type', Swipe::POSITIVE)->where('created_at', '>=', $since);
        $likesSent = (clone $likes)->count();
        $likedBack = (clone $likes)->whereExists(fn ($q) => $q->selectRaw('1')->from('matches')->where(fn ($q) => $q
            ->where(fn ($q) => $q->whereColumn('matches.user_one_id', 'swipes.swiper_id')->whereColumn('matches.user_two_id', 'swipes.swiped_id'))
            ->orWhere(fn ($q) => $q->whereColumn('matches.user_one_id', 'swipes.swiped_id')->whereColumn('matches.user_two_id', 'swipes.swiper_id'))))
            ->count();

        $matches = MatchRecord::query()->where('created_at', '>=', $since)->with('conversation:id,match_id')->get(['id', 'created_at']);
        $conversationIds = $matches->pluck('conversation.id')->filter();

        $threads = Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->orderBy('id')
            ->get(['conversation_id', 'sender_id', 'created_at'])
            ->groupBy('conversation_id');

        $started = $threads->count();
        $connected = $threads->filter(fn ($t) => $t->pluck('sender_id')->unique()->count() >= 2)->count();

        $toFirstMessage = $matches
            ->filter(fn ($m) => $m->conversation && $threads->has($m->conversation->id))
            ->map(fn ($m) => $m->created_at->diffInMinutes($threads[$m->conversation->id]->first()->created_at, true));

        $toReply = $threads->map(function ($t) {
            $first = $t->first();
            $reply = $t->first(fn ($m) => $m->sender_id !== $first->sender_id);

            return $reply ? $first->created_at->diffInMinutes($reply->created_at, true) : null;
        })->filter(fn ($v) => $v !== null);

        return [
            'days' => $days,
            'likes_sent' => $likesSent,
            'like_to_match_rate' => $this->rate($likedBack, $likesSent),
            'matches' => $matches->count(),
            'conversation_started_rate' => $this->rate($started, $matches->count()),
            // Both people wrote at least one message: the outcome matching is ultimately for.
            'connected_rate' => $this->rate($connected, $matches->count()),
            'reply_rate' => $this->rate($connected, $started),
            'median_minutes_to_first_message' => $this->median($toFirstMessage),
            'median_minutes_to_reply' => $this->median($toReply),
        ];
    }

    /**
     * @return array{cutoff: ?string, train: int, test: int, like_auc: ?float, like_top_quarter_rate: ?float, like_base_rate: ?float, pairs: int, match_auc: ?float, match_top_quarter_rate: ?float, match_base_rate: ?float}
     */
    public function backtest(float $holdout = 0.2, int $maxTest = 5000): array
    {
        $total = Swipe::count();
        $testCount = min($maxTest, (int) floor($total * $holdout));

        $empty = ['cutoff' => null, 'train' => $total, 'test' => 0, 'like_auc' => null, 'like_top_quarter_rate' => null,
            'like_base_rate' => null, 'pairs' => 0, 'match_auc' => null, 'match_top_quarter_rate' => null, 'match_base_rate' => null];

        if ($testCount < 20) {
            return $empty;
        }

        $test = Swipe::query()->latest('updated_at')->latest('id')->limit($testCount)->get();
        $cutoff = $test->min('updated_at');

        $users = User::query()
            ->whereIn('id', $test->pluck('swiper_id')->merge($test->pluck('swiped_id'))->unique())
            ->with('approvedPhotos')
            ->get()
            ->each(fn (User $u) => $u->setRelation('photos', $u->approvedPhotos))
            ->keyBy('id');

        $tastes = [];
        $taste = function (int $id) use (&$tastes, $users, $cutoff) {
            return $tastes[$id] ??= $this->signals->taste($users[$id], $cutoff);
        };

        $predict = function (int $from, int $to) use ($users, $taste) {
            return $this->scorer->likeProbability($users[$from], $taste($from), $users[$to], $users[$from]->distanceTo($users[$to]));
        };

        $likes = [];
        foreach ($test as $swipe) {
            if (! isset($users[$swipe->swiper_id], $users[$swipe->swiped_id])) {
                continue;
            }
            $likes[] = [$predict($swipe->swiper_id, $swipe->swiped_id), in_array($swipe->type, Swipe::POSITIVE, true)];
        }

        // Pairs where both people have decided, at least one decision in the test window.
        $decisions = Swipe::query()
            ->whereIn('swiper_id', $users->keys())
            ->whereIn('swiped_id', $users->keys())
            ->get(['swiper_id', 'swiped_id', 'type'])
            ->keyBy(fn ($s) => "{$s->swiper_id}:{$s->swiped_id}");

        $pairs = [];
        foreach ($test as $swipe) {
            [$a, $b] = [min($swipe->swiper_id, $swipe->swiped_id), max($swipe->swiper_id, $swipe->swiped_id)];
            if (isset($pairs["{$a}:{$b}"]) || ! isset($decisions["{$a}:{$b}"], $decisions["{$b}:{$a}"], $users[$a], $users[$b])) {
                continue;
            }
            $pAB = $predict($a, $b);
            $pBA = $predict($b, $a);
            $pairs["{$a}:{$b}"] = [
                2 * $pAB * $pBA / max(0.0001, $pAB + $pBA),
                in_array($decisions["{$a}:{$b}"]->type, Swipe::POSITIVE, true) && in_array($decisions["{$b}:{$a}"]->type, Swipe::POSITIVE, true),
            ];
        }

        return [
            'cutoff' => $cutoff?->toIso8601String(),
            'train' => $total - $testCount,
            'test' => count($likes),
            'like_auc' => $this->auc($likes),
            'like_top_quarter_rate' => $this->topQuarterRate($likes),
            'like_base_rate' => $this->rate(count(array_filter($likes, fn ($l) => $l[1])), count($likes)),
            'pairs' => count($pairs),
            'match_auc' => $this->auc(array_values($pairs)),
            'match_top_quarter_rate' => $this->topQuarterRate(array_values($pairs)),
            'match_base_rate' => $this->rate(count(array_filter($pairs, fn ($p) => $p[1])), count($pairs)),
        ];
    }

    /**
     * Chemistry report: does the chemistry model predict real conversations on matches it has
     * not seen, is a model live, and how do pairs it may adjust compare with the control group?
     *
     * @return array<string, mixed>
     */
    public function chemistryBacktest(float $holdout = 0.25, int $days = 90): array
    {
        $treated = [0, 0];
        $control = [0, 0];

        MatchOutcome::query()->where('matched_at', '>=', now()->subDays($days))->each(function (MatchOutcome $outcome) use (&$treated, &$control) {
            $label = $this->outcomes->label($outcome);
            if ($label === null) {
                return;
            }
            if ($this->chemistry->inHoldout($outcome->user_one_id, $outcome->user_two_id)) {
                $control[0] += $label ? 1 : 0;
                $control[1]++;
            } else {
                $treated[0] += $label ? 1 : 0;
                $treated[1]++;
            }
        });

        $active = $this->chemistry->activeModel();

        return [
            ...$this->chemistry->backtest($holdout),
            'ranking_enabled' => (bool) config('frinder.chemistry.ranking'),
            'model_active' => $active !== null,
            'model_trained_at' => $active?->trained_at?->toIso8601String(),
            'days' => $days,
            'adjusted_pairs' => $treated[1],
            'adjusted_rate' => $this->rate($treated[0], $treated[1]),
            'control_pairs' => $control[1],
            'control_rate' => $this->rate($control[0], $control[1]),
        ];
    }

    /** @param  list<array{float, bool}>  $scored */
    private function auc(array $scored): ?float
    {
        return RankingStats::auc($scored);
    }

    /** @param  list<array{float, bool}>  $scored */
    private function topQuarterRate(array $scored): ?float
    {
        return RankingStats::topQuarterRate($scored);
    }

    private function rate(int $part, int $whole): ?float
    {
        return $whole > 0 ? round($part / $whole, 4) : null;
    }

    private function median(Collection $values): ?int
    {
        if ($values->isEmpty()) {
            return null;
        }

        $sorted = $values->sort()->values();

        return (int) round($sorted[intdiv($sorted->count(), 2)]);
    }
}
