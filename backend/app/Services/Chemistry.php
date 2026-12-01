<?php

namespace App\Services;

use App\Models\ChemistryModel;
use App\Models\MatchOutcome;
use App\Models\User;
use App\Models\UserSignal;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Conversation chemistry ("Resonance"): do these two people's chat styles go together?
 *
 * Each person's style (ChatStyle) is turned into a score per trait from -1 to +1: where they
 * sit among people of their gender, pulled towards 0 while they have few messages. A small
 * logistic regression then predicts whether a match became a real conversation from
 *
 *   main effects   each person's own scores and their own track record. These soak up
 *                  "this person is simply good at chatting", which is not chemistry.
 *   interactions   score_a × score_b per trait, plus how much their chatting hours overlap.
 *                  A positive weight means similar styles click; negative means opposites do.
 *
 * Only the interactions are used to rank the deck. Because a person's scores are centred on 0,
 * the adjustment averages out to nothing across all the people who see them: chemistry
 * reorders who you are shown to, it never marks anyone down for how they write.
 *
 * A trained model changes nothing until it has proved itself on matches it never saw
 * (see backtest()), and `frinder.chemistry.ranking` is on.
 */
class Chemistry
{
    /** A chemistry adjustment at least this strong is worth telling people about. */
    public const EXPLAIN_AT = 0.15;

    /** Genders with fewer known chatters than this are compared against everyone instead. */
    private const MIN_GROUP = 30;

    private const GRID_POINTS = 41;

    /** A style counts for half once someone has sent this many messages. */
    private const SHRINK = 8;

    /** Someone's own success rate is pulled towards the average by this many imaginary matches. */
    private const PROPENSITY_PRIOR = 4;

    /** Refits with scrambled pairings that the real model has to beat. */
    private const NULL_RUNS = 20;

    private const MAIN_COLUMNS = 8; // intercept + 6 traits + propensity

    private ?ChemistryModel $active = null;

    private bool $activeLoaded = false;

    public function __construct(private ConversationOutcomes $outcomes, private ChatStyle $styles) {}

    // ---------------------------------------------------------------------------------------
    // Ranking the deck
    // ---------------------------------------------------------------------------------------

    /**
     * How much to move this pair's score, as a log-multiplier within ±max_logit. Exactly 0.0
     * when ranking is off, no model has passed its backtest, the pair is in the control group,
     * or either person's style isn't known yet.
     */
    public function delta(User $me, ?UserSignal $mine, User $them, ?UserSignal $theirs): float
    {
        if (! config('frinder.chemistry.ranking')) {
            return 0.0;
        }

        $model = $this->activeModel();
        if ($model === null || $this->inHoldout($me->id, $them->id)) {
            return 0.0;
        }

        $max = (float) config('frinder.chemistry.max_logit');

        return max(-$max, min($max, $this->logit($mine?->style, $me->gender, $theirs?->style, $them->gender, $model->params)));
    }

    /** The control group: a fixed share of pairs that chemistry never touches. */
    public function inHoldout(int $a, int $b): bool
    {
        return crc32(min($a, $b).':'.max($a, $b)) % 100 < (int) config('frinder.chemistry.holdout_percent');
    }

    public function activeModel(): ?ChemistryModel
    {
        if (! $this->activeLoaded) {
            $this->active = ChemistryModel::query()->where('active', true)->latest('id')->first();
            $this->activeLoaded = true;
        }

        return $this->active;
    }

    /** The interaction part of the model for one pair: positive means their styles go together. */
    public function logit(?array $a, ?string $genderA, ?array $b, ?string $genderB, array $params): float
    {
        $features = $this->features($a, $genderA, $b, $genderB, $params);
        $weights = $params['weights'];

        $sum = ($weights['hours'] ?? 0.0) * $features['hours'];
        foreach (ChatStyle::TRAITS as $i => $trait) {
            $sum += ($weights['interaction'][$trait] ?? 0.0) * $features['interaction'][$i];
        }

        return $sum;
    }

    // ---------------------------------------------------------------------------------------
    // Training
    // ---------------------------------------------------------------------------------------

    /**
     * Fit the model on every match whose outcome is settled.
     *
     * @param  CarbonInterface|null  $before  pretend it is this moment: only earlier matches, judged by what was known then
     * @return array<string, mixed>|null the model parameters, or null when there is too little to learn from
     */
    public function fit(?CarbonInterface $before = null): ?array
    {
        $design = $this->design($before);

        return $design === null ? null : $this->params($design, $this->logistic($design['X'], $design['y']));
    }

    /**
     * Does chemistry predict anything? Train on older matches, predict the newest ones, and
     * compare a model with the interaction terms against one without them. To count, the gain
     * also has to beat every refit where the pairings were scrambled, which is what chance
     * alone produces.
     *
     * @return array<string, mixed>
     */
    public function backtest(float $holdout = 0.25): array
    {
        $result = [
            'labelled' => 0, 'positives' => 0, 'base_rate' => null, 'cutoff' => null, 'train' => 0, 'test' => 0,
            'test_positives' => 0, 'auc_main' => null, 'auc_chemistry' => null, 'auc_gain' => null,
            'null_gain_max' => null, 'top_quarter_rate' => null, 'test_base_rate' => null, 'verdict' => 'no_data',
        ];

        $now = $this->design(null);
        if ($now === null) {
            return $result;
        }

        $rows = $now['rows'];
        $result = [...$result, 'labelled' => count($rows), 'positives' => $now['positives'], 'base_rate' => round($now['context']['base_rate'], 4)];

        $testCount = (int) floor(count($rows) * $holdout);
        if ($testCount < 1) {
            return $result;
        }

        $cutoff = $rows[count($rows) - $testCount]->matched_at;
        $test = array_values(array_filter($rows, fn (MatchOutcome $o) => $o->matched_at->gte($cutoff)));
        $train = $this->design($cutoff);
        $result = [...$result, 'cutoff' => $cutoff->toIso8601String(), 'test' => count($test), 'verdict' => 'inconclusive'];

        if ($train === null) {
            return $result;
        }

        $full = $this->logistic($train['X'], $train['y']);
        $main = $this->logistic(array_map(fn ($x) => array_slice($x, 0, self::MAIN_COLUMNS), $train['X']), $train['y']);

        $testX = [];
        $testY = [];
        foreach ($test as $outcome) {
            $testX[] = $this->row($outcome, $train, null);
            $testY[] = $now['labels'][$outcome->id];
        }

        $score = fn (array $weights) => array_map(
            fn ($x, $y) => [$this->dot($weights, array_slice($x, 0, count($weights))), $y], $testX, $testY
        );

        $aucMain = RankingStats::auc($score($main));
        $aucFull = RankingStats::auc($score($full));
        $positives = count(array_filter($testY));

        $result = [...$result,
            'train' => count($train['X']),
            'test_positives' => $positives,
            'auc_main' => $aucMain,
            'auc_chemistry' => $aucFull,
            'top_quarter_rate' => RankingStats::topQuarterRate($score($full)),
            'test_base_rate' => round($positives / count($testY), 4),
        ];

        $minClass = (int) config('frinder.chemistry.min_test_class');
        if ($aucMain === null || $aucFull === null || $positives < $minClass || count($testY) - $positives < $minClass) {
            return $result;
        }

        // What chance looks like: keep everyone's own traits, scramble who was paired with whom.
        $nullMax = null;
        for ($run = 0; $run < self::NULL_RUNS; $run++) {
            $order = (new Randomizer(new Mt19937(7919 + $run)))->shuffleArray(array_keys($train['X']));
            $scrambled = [];
            foreach ($train['X'] as $i => $x) {
                $scrambled[] = [...array_slice($x, 0, self::MAIN_COLUMNS), ...array_slice($train['X'][$order[$i]], self::MAIN_COLUMNS)];
            }
            $gain = RankingStats::auc($score($this->logistic($scrambled, $train['y']))) - $aucMain;
            $nullMax = $nullMax === null ? $gain : max($nullMax, $gain);
        }

        $gain = round($aucFull - $aucMain, 4);

        return [...$result,
            'auc_gain' => $gain,
            'null_gain_max' => round($nullMax, 4),
            'verdict' => $gain >= (float) config('frinder.chemistry.min_auc_gain') && $gain > $nullMax ? 'ready' : 'no_gain',
        ];
    }

    /**
     * The nightly run: backtest, fit on everything, and store the result. The new model is
     * active only if it has enough data and passed the backtest; otherwise nothing is active.
     */
    public function retrain(): ?ChemistryModel
    {
        $metrics = $this->backtest();
        $params = $this->fit();

        if ($params === null) {
            return null;
        }

        $passes = $metrics['verdict'] === 'ready'
            && $params['labelled'] >= (int) config('frinder.chemistry.min_labelled')
            && $params['positives'] >= (int) config('frinder.chemistry.min_positives');

        $model = DB::transaction(function () use ($params, $metrics, $passes) {
            ChemistryModel::query()->where('active', true)->update(['active' => false]);

            return ChemistryModel::create(['params' => $params, 'metrics' => $metrics, 'active' => $passes, 'trained_at' => now()]);
        });

        // Keep a month of history.
        ChemistryModel::query()->where('id', '<=', $model->id - 30)->delete();
        $this->activeLoaded = false;

        return $model;
    }

    // ---------------------------------------------------------------------------------------
    // Internals
    // ---------------------------------------------------------------------------------------

    /**
     * Everything needed to fit: one feature row per settled match, plus the context (percentile
     * grids, base rate, per-person history) needed to build rows for other pairs the same way.
     *
     * @return array{X: list<list<float>>, y: list<bool>, rows: list<MatchOutcome>, labels: array<int, bool>, positives: int, context: array, byUser: array, users: Collection, tally: array}|null
     */
    private function design(?CarbonInterface $asOf): ?array
    {
        $all = MatchOutcome::query()
            ->whereNotNull('computed_at')
            ->when($asOf, fn ($q) => $q->where('matched_at', '<', $asOf))
            ->orderBy('matched_at')
            ->orderBy('id')
            ->get();

        $byUser = [];
        foreach ($all as $outcome) {
            $byUser[$outcome->user_one_id][] = $outcome;
            $byUser[$outcome->user_two_id][] = $outcome;
        }

        $users = User::query()->whereIn('id', array_keys($byUser))->get(['id', 'gender', 'account_status', 'risk_score'])->keyBy('id');
        // Scammers write long, fast, question-filled chats. They must not teach the model what good looks like.
        $trusted = fn (int $id) => isset($users[$id])
            && $users[$id]->account_status === User::STATUS_ACTIVE
            && $users[$id]->risk_score < TrustService::WATCH;

        $rows = [];
        $labels = [];
        $tally = [];
        foreach ($all as $outcome) {
            $label = $this->outcomes->label($outcome, $asOf);
            if ($label === null || ! $trusted($outcome->user_one_id) || ! $trusted($outcome->user_two_id)) {
                continue;
            }
            $rows[] = $outcome;
            $labels[$outcome->id] = $label;
            foreach ([$outcome->user_one_id, $outcome->user_two_id] as $id) {
                $tally[$id] ??= [0, 0];
                $tally[$id][0] += $label ? 1 : 0;
                $tally[$id][1]++;
            }
        }

        $positives = count(array_filter($labels));
        if (count($rows) < 20 || $positives === 0 || $positives === count($rows)) {
            return null;
        }

        $styles = [];
        foreach ($byUser as $id => $outcomes) {
            $styles[$id] = $this->styles->fingerprint($id, $outcomes);
        }

        $design = [
            'rows' => $rows,
            'labels' => $labels,
            'positives' => $positives,
            'byUser' => $byUser,
            'users' => $users,
            'tally' => $tally,
            'context' => [
                'grids' => $this->grids($styles, $users),
                'base_rate' => max(0.02, min(0.98, $positives / count($rows))),
                'overlap_mean' => 0.0,
            ],
        ];

        // Each person's style for a row leaves that row out, so a chat can't predict itself.
        $pairs = [];
        $overlaps = [];
        foreach ($rows as $outcome) {
            $a = $this->styles->fingerprint($outcome->user_one_id, $byUser[$outcome->user_one_id], $outcome->id);
            $b = $this->styles->fingerprint($outcome->user_two_id, $byUser[$outcome->user_two_id], $outcome->id);
            $pairs[$outcome->id] = [$a, $b];
            if ($a['known'] && $b['known']) {
                $overlaps[] = $this->overlap($a['hours'], $b['hours']);
            }
        }
        $design['context']['overlap_mean'] = $overlaps ? array_sum($overlaps) / count($overlaps) : 0.0;

        $design['X'] = [];
        $design['y'] = [];
        foreach ($rows as $outcome) {
            $design['X'][] = $this->row($outcome, $design, $pairs[$outcome->id]);
            $design['y'][] = $labels[$outcome->id];
        }

        return $design;
    }

    /**
     * One feature row: [1, six main effects, propensity, six interactions, hours overlap].
     *
     * @param  array{0: array, 1: array}|null  $styles  both people's leave-one-out styles when the row
     *                                                  is being trained on; null for an unseen pair
     */
    private function row(MatchOutcome $outcome, array $design, ?array $styles): array
    {
        [$one, $two] = [$outcome->user_one_id, $outcome->user_two_id];
        $training = $styles !== null;
        $styles ??= [
            isset($design['byUser'][$one]) ? $this->styles->fingerprint($one, $design['byUser'][$one]) : null,
            isset($design['byUser'][$two]) ? $this->styles->fingerprint($two, $design['byUser'][$two]) : null,
        ];

        $features = $this->features(
            $styles[0], $design['users']->get($one)?->gender,
            $styles[1], $design['users']->get($two)?->gender,
            $design['context'],
        );

        $own = $training ? ($design['labels'][$outcome->id] ? 1 : 0) : null;
        $propensity = $this->propensity($design['tally'][$one] ?? [0, 0], $own, $design['context']['base_rate'])
            + $this->propensity($design['tally'][$two] ?? [0, 0], $own, $design['context']['base_rate']);

        return [1.0, ...$features['main'], $propensity, ...$features['interaction'], $features['hours']];
    }

    /** How this person's matches usually go, relative to average, leaving out the row in hand. */
    private function propensity(array $tally, ?int $own, float $base): float
    {
        [$positives, $n] = $tally;
        if ($own !== null) {
            $positives -= $own;
            $n--;
        }

        $rate = ($positives + $base * self::PROPENSITY_PRIOR) / ($n + self::PROPENSITY_PRIOR);
        $rate = max(0.01, min(0.99, $rate));

        return log($rate / (1 - $rate)) - log($base / (1 - $base));
    }

    /**
     * @param  array{grids: array, overlap_mean: float}  $context  a model's params, or a design's context
     * @return array{main: list<float>, interaction: list<float>, hours: float}
     */
    private function features(?array $a, ?string $genderA, ?array $b, ?string $genderB, array $context): array
    {
        $ua = $this->scores($a, $genderA, $context['grids']);
        $ub = $this->scores($b, $genderB, $context['grids']);

        $bothKnown = ($a['known'] ?? false) && ($b['known'] ?? false) && ! empty($a['hours']) && ! empty($b['hours']);

        return [
            'main' => array_map(fn ($x, $y) => $x + $y, $ua, $ub),
            'interaction' => array_map(fn ($x, $y) => $x * $y, $ua, $ub),
            'hours' => $bothKnown ? $this->overlap($a['hours'], $b['hours']) - $context['overlap_mean'] : 0.0,
        ];
    }

    /**
     * A style as scores from -1 (far less than people like you) to +1 (far more), one per trait.
     * All zeros when the style isn't known, which makes every interaction with it zero too.
     *
     * @return list<float>
     */
    private function scores(?array $style, ?string $gender, array $grids): array
    {
        if (! ($style['known'] ?? false)) {
            return array_fill(0, count(ChatStyle::TRAITS), 0.0);
        }

        $grid = $grids[$gender ?? ''] ?? $grids['all'];
        $shrink = $style['messages'] / ($style['messages'] + self::SHRINK);

        return array_map(function (string $trait) use ($style, $grid, $shrink) {
            $value = $style[$trait] ?? null;
            $points = $grid[$trait] ?? [];
            if ($value === null || ! $points) {
                return 0.0;
            }

            $below = 0;
            $equal = 0;
            foreach ($points as $point) {
                $below += $point < $value ? 1 : 0;
                $equal += $point == $value ? 1 : 0;
            }

            return (2 * ($below + 0.5 * $equal) / count($points) - 1) * $shrink;
        }, ChatStyle::TRAITS);
    }

    /**
     * Per trait, the spread of values among people with a known style: for everyone, and for
     * each gender that has enough people. Comparing within gender stops a trait like "writes
     * first" from simply standing in for gender.
     *
     * @return array<string, array<string, list<float>>>
     */
    private function grids(array $styles, Collection $users): array
    {
        $groups = ['all' => []];
        foreach ($styles as $id => $style) {
            if (! $style['known']) {
                continue;
            }
            $groups['all'][] = $style;
            if ($gender = $users->get($id)?->gender) {
                $groups[$gender][] = $style;
            }
        }

        $grids = [];
        foreach ($groups as $group => $members) {
            if ($group !== 'all' && count($members) < self::MIN_GROUP) {
                continue;
            }
            foreach (ChatStyle::TRAITS as $trait) {
                $values = array_values(array_filter(array_column($members, $trait), fn ($v) => $v !== null));
                sort($values);
                $count = count($values);
                if ($count > self::GRID_POINTS) {
                    $values = array_map(
                        fn ($i) => $values[(int) round($i * ($count - 1) / (self::GRID_POINTS - 1))],
                        range(0, self::GRID_POINTS - 1)
                    );
                }
                $grids[$group][$trait] = $values;
            }
        }

        return $grids;
    }

    /** Share of two people's chatting that happens in the same hours (0 to 1). */
    private function overlap(array $a, array $b): float
    {
        $sum = 0.0;
        for ($hour = 0; $hour < 24; $hour++) {
            $sum += min($a[$hour] ?? 0, $b[$hour] ?? 0);
        }

        return $sum;
    }

    private function params(array $design, array $weights): array
    {
        $traits = count(ChatStyle::TRAITS);

        return [
            'version' => 1,
            'grids' => $design['context']['grids'],
            'base_rate' => round($design['context']['base_rate'], 4),
            'overlap_mean' => round($design['context']['overlap_mean'], 4),
            'weights' => [
                'intercept' => round($weights[0], 4),
                'main' => array_combine(ChatStyle::TRAITS, array_map(fn ($w) => round($w, 4), array_slice($weights, 1, $traits))),
                'propensity' => round($weights[1 + $traits], 4),
                'interaction' => array_combine(ChatStyle::TRAITS, array_map(fn ($w) => round($w, 4), array_slice($weights, 2 + $traits, $traits))),
                'hours' => round($weights[2 + 2 * $traits], 4),
            ],
            'labelled' => count($design['rows']),
            'positives' => $design['positives'],
        ];
    }

    /**
     * Ridge logistic regression by Newton's method. The intercept (column 0) isn't penalised.
     *
     * @param  list<list<float>>  $X
     * @param  list<bool>  $y
     * @return list<float>
     */
    private function logistic(array $X, array $y): array
    {
        $ridge = (float) config('frinder.chemistry.ridge');
        $d = count($X[0]);
        $w = array_fill(0, $d, 0.0);

        for ($iteration = 0; $iteration < 30; $iteration++) {
            $gradient = array_fill(0, $d, 0.0);
            $hessian = array_fill(0, $d, array_fill(0, $d, 0.0));

            foreach ($X as $i => $x) {
                $p = 1 / (1 + exp(-max(-30.0, min(30.0, $this->dot($w, $x)))));
                $residual = $p - ($y[$i] ? 1.0 : 0.0);
                $curve = max(1e-6, $p * (1 - $p));

                for ($j = 0; $j < $d; $j++) {
                    if ($x[$j] == 0.0) {
                        continue;
                    }
                    $gradient[$j] += $residual * $x[$j];
                    for ($k = $j; $k < $d; $k++) {
                        $hessian[$j][$k] += $curve * $x[$j] * $x[$k];
                    }
                }
            }

            for ($j = 0; $j < $d; $j++) {
                for ($k = 0; $k < $j; $k++) {
                    $hessian[$j][$k] = $hessian[$k][$j];
                }
                if ($j > 0) {
                    $gradient[$j] += $ridge * $w[$j];
                    $hessian[$j][$j] += $ridge;
                }
            }
            $hessian[0][0] += 1e-9;

            $step = $this->solve($hessian, $gradient);
            $largest = max(array_map('abs', $step));
            $scale = $largest > 5 ? 5 / $largest : 1.0; // never leap further than the data can justify

            foreach ($step as $j => $value) {
                $w[$j] -= $scale * $value;
            }

            if ($largest < 1e-7) {
                break;
            }
        }

        return $w;
    }

    /** Solve A·x = b by Gaussian elimination with partial pivoting. */
    private function solve(array $a, array $b): array
    {
        $n = count($b);

        for ($column = 0; $column < $n; $column++) {
            $pivot = $column;
            for ($row = $column + 1; $row < $n; $row++) {
                if (abs($a[$row][$column]) > abs($a[$pivot][$column])) {
                    $pivot = $row;
                }
            }
            [$a[$column], $a[$pivot]] = [$a[$pivot], $a[$column]];
            [$b[$column], $b[$pivot]] = [$b[$pivot], $b[$column]];

            if (abs($a[$column][$column]) < 1e-12) {
                continue;
            }

            for ($row = $column + 1; $row < $n; $row++) {
                $factor = $a[$row][$column] / $a[$column][$column];
                if ($factor == 0.0) {
                    continue;
                }
                for ($k = $column; $k < $n; $k++) {
                    $a[$row][$k] -= $factor * $a[$column][$k];
                }
                $b[$row] -= $factor * $b[$column];
            }
        }

        $x = array_fill(0, $n, 0.0);
        for ($row = $n - 1; $row >= 0; $row--) {
            if (abs($a[$row][$row]) < 1e-12) {
                continue;
            }
            $sum = $b[$row];
            for ($k = $row + 1; $k < $n; $k++) {
                $sum -= $a[$row][$k] * $x[$k];
            }
            $x[$row] = $sum / $a[$row][$row];
        }

        return $x;
    }

    private function dot(array $weights, array $x): float
    {
        $sum = 0.0;
        foreach ($weights as $j => $weight) {
            $sum += $weight * $x[$j];
        }

        return $sum;
    }
}
