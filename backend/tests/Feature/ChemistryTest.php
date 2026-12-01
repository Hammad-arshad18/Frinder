<?php

namespace Tests\Feature;

use App\Models\ChemistryModel;
use App\Models\MatchOutcome;
use App\Models\User;
use App\Models\UserSignal;
use App\Services\ChatStyle;
use App\Services\Chemistry;
use App\Services\DiscoveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ChemistryTest extends TestCase
{
    use RefreshDatabase;

    private const LONG = 180;

    private const SHORT = 25;

    /** @var Collection<int, User> */
    private Collection $men;

    /** @var Collection<int, User> */
    private Collection $women;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'frinder.chemistry.min_labelled' => 100,
            'frinder.chemistry.min_positives' => 30,
            'frinder.chemistry.min_test_class' => 10,
        ]);
    }

    private function writesLong(User $user): bool
    {
        $index = $this->men->search(fn (User $u) => $u->is($user));

        return $index !== false
            ? $index % 2 === 0
            : intdiv($this->women->search(fn (User $u) => $u->is($user)), 2) % 2 === 0;
    }

    /**
     * 30 men and 30 women, half of each writing long messages and half short ones, with 300
     * settled matches between them. `$chance(bool $aLong, bool $bLong)` is how likely a match
     * between those two styles is to become a real conversation.
     */
    private function world(callable $chance): void
    {
        $this->men = collect(range(0, 29))->map(fn () => $this->man());
        $this->women = collect(range(0, 29))->map(fn () => $this->woman());

        mt_srand(20261205);
        $day = 320;

        foreach ([0, 1, 3, 4, 6, 9, 11, 14, 17, 22] as $offset) {
            foreach ($this->men as $i => $man) {
                $woman = $this->women[($i + $offset) % 30];
                $real = mt_rand() / mt_getrandmax() < $chance($this->writesLong($man), $this->writesLong($woman));
                $this->settle($man, $woman, $real, $day);
                $day--;
            }
        }
    }

    private function settle(User $man, User $woman, bool $real, int $daysAgo): MatchOutcome
    {
        $messages = $real ? 6 : 2;
        $side = fn (User $user) => [
            'messages' => $messages,
            'chars' => $messages * ($this->writesLong($user) ? self::LONG : self::SHORT),
            // Half of every message count, so these habits are identical for everyone.
            'questions' => intdiv($messages, 2),
            'emoji_messages' => intdiv($messages, 2),
            'turns' => $messages,
            'replies' => $messages - 1,
            'reply_minutes_median' => 20,
            'hours' => array_replace(array_fill(0, 24, 0), [18 => $messages]),
        ];
        $matchedAt = now()->subDays($daysAgo);

        return MatchOutcome::create([
            'match_id' => 100000 + $daysAgo,
            'user_one_id' => $man->id,
            'user_two_id' => $woman->id,
            'matched_at' => $matchedAt,
            'first_sender_id' => $man->id,
            'first_message_at' => $matchedAt,
            'last_message_at' => $matchedAt->copy()->addDay(),
            'resonant_at' => $real ? $matchedAt->copy()->addDay() : null,
            'side_one' => $side($man),
            'side_two' => $side($woman),
            'turns' => $messages * 2 - 1,
            'computed_at' => now(),
        ]);
    }

    private function oppositesClick(): callable
    {
        return fn (bool $a, bool $b) => $a !== $b ? 0.8 : 0.15;
    }

    /** A man and a woman who have never matched each other and aren't in the control group. */
    private function strangers(bool $manLong, bool $womanLong): array
    {
        $chemistry = app(Chemistry::class);
        $met = MatchOutcome::all()->map(fn (MatchOutcome $o) => "{$o->user_one_id}:{$o->user_two_id}")->flip();

        foreach ($this->men as $man) {
            foreach ($this->women as $woman) {
                if ($this->writesLong($man) === $manLong && $this->writesLong($woman) === $womanLong
                    && ! $met->has("{$man->id}:{$woman->id}") && ! $chemistry->inHoldout($man->id, $woman->id)) {
                    return [$man, $woman];
                }
            }
        }

        $this->fail('No such pair in the synthetic world.');
    }

    public function test_a_chat_style_is_built_from_outcomes_and_needs_enough_messages(): void
    {
        $this->world($this->oppositesClick());
        $styles = app(ChatStyle::class);
        $man = $this->men[0];
        $outcomes = MatchOutcome::where('user_one_id', $man->id)->get();

        $style = $styles->fingerprint($man->id, $outcomes);
        $this->assertTrue($style['known']);
        $this->assertEquals(self::LONG, $style['length']);
        $this->assertEquals(1.0, $style['opener']);
        $this->assertEquals(1.0, $style['hours'][18]);

        $this->assertFalse($styles->fingerprint($man->id, $outcomes->take(1))['known'], 'one conversation is not a style');
        $this->assertSame(
            $style['messages'] - $outcomes[0]->side_one['messages'],
            $styles->fingerprint($man->id, $outcomes, $outcomes[0]->id)['messages'],
            'a row can be left out'
        );

        $this->assertSame(60, $styles->refreshAll());
        $this->assertEquals(self::LONG, UserSignal::find($man->id)->style['length']);
    }

    public function test_it_learns_that_opposite_styles_click(): void
    {
        $this->world($this->oppositesClick());
        $chemistry = app(Chemistry::class);

        $params = $chemistry->fit();
        $this->assertSame(300, $params['labelled']);
        $this->assertLessThan(-1.0, $params['weights']['interaction']['length'], 'long × short should score as a good pairing');
        // Nothing else varies between these people, so nothing else should be given an opinion.
        foreach (['pace', 'curiosity', 'burst', 'expressive', 'opener'] as $trait) {
            $this->assertEqualsWithDelta(0.0, $params['weights']['interaction'][$trait], 0.001);
        }

        $backtest = $chemistry->backtest();
        $this->assertSame('ready', $backtest['verdict']);
        $this->assertGreaterThan($backtest['auc_main'] + 0.1, $backtest['auc_chemistry']);
        $this->assertGreaterThan($backtest['null_gain_max'], $backtest['auc_gain']);
        $this->assertGreaterThan($backtest['test_base_rate'], $backtest['top_quarter_rate']);

        $this->artisan('frinder:chemistry')->assertSuccessful();
        $this->assertTrue(ChemistryModel::sole()->active);
        $this->artisan('frinder:evaluate-matching')->assertSuccessful();
    }

    public function test_random_outcomes_never_put_a_model_live(): void
    {
        $this->world(fn () => 0.45);

        $this->artisan('frinder:chemistry')->assertSuccessful();

        $model = ChemistryModel::sole();
        $this->assertFalse($model->active);
        $this->assertNotSame('ready', $model->metrics['verdict']);
    }

    public function test_being_a_good_chatter_is_not_chemistry(): void
    {
        // Long writers do better with everyone. That is a fact about them, not about any pair.
        $this->world(fn (bool $a, bool $b) => 1 / (1 + exp(1.4 - 1.4 * ((int) $a + (int) $b))));
        $chemistry = app(Chemistry::class);

        $params = $chemistry->fit();

        $this->assertGreaterThan(0.3, $params['weights']['main']['length'] + $params['weights']['propensity']);
        $this->assertLessThan(0.5, abs($params['weights']['interaction']['length']));
        $this->assertNotSame('ready', $chemistry->backtest()['verdict']);
    }

    public function test_the_deck_only_moves_when_ranking_is_on_and_a_model_has_passed(): void
    {
        $this->world($this->oppositesClick());
        [$man, $opposite] = $this->strangers(false, true);
        [, $alike] = $this->strangers(false, false);
        $signal = fn (User $user) => UserSignal::find($user->id);
        $delta = fn (User $woman) => app(Chemistry::class)->delta($man, $signal($man), $woman, $signal($woman));
        $scores = fn () => app(DiscoveryService::class)->deck($man, null, 50)['items']->pluck('discovery_score', 'id');

        // Trained and passed, but ranking is off: nothing moves.
        $this->artisan('frinder:chemistry')->assertSuccessful();
        $this->assertSame(0.0, $delta($opposite));
        $before = $scores();

        config(['frinder.chemistry.ranking' => true]);
        $max = config('frinder.chemistry.max_logit');

        $this->assertGreaterThan(0.1, $delta($opposite));
        $this->assertLessThan(-0.1, $delta($alike));
        $this->assertLessThanOrEqual($max, $delta($opposite));
        $this->assertGreaterThanOrEqual(-$max, $delta($alike));

        $after = $scores();
        $this->assertEqualsWithDelta($before[$opposite->id] * exp($delta($opposite)), $after[$opposite->id], 0.001);
        $this->assertEqualsWithDelta($before[$alike->id] * exp($delta($alike)), $after[$alike->id], 0.001);

        // Someone whose style isn't known yet is left exactly where they were.
        $newcomer = $this->woman();
        $this->assertSame(0.0, $delta($newcomer));

        // Without a model that passed, ranking being on changes nothing.
        ChemistryModel::query()->update(['active' => false]);
        $this->assertSame(0.0, $delta($opposite));
        $this->assertEquals($before->all(), $scores()->except($newcomer->id)->all());
    }

    public function test_control_pairs_are_never_adjusted(): void
    {
        $this->world($this->oppositesClick());
        $this->artisan('frinder:chemistry')->assertSuccessful();
        config(['frinder.chemistry.ranking' => true]);
        $chemistry = app(Chemistry::class);

        $held = 0;
        foreach ($this->men as $man) {
            foreach ($this->women as $woman) {
                if ($chemistry->inHoldout($man->id, $woman->id)) {
                    $held++;
                    $this->assertSame(0.0, $chemistry->delta($man, UserSignal::find($man->id), $woman, UserSignal::find($woman->id)));
                }
            }
        }

        // 15% of 900 pairs, give or take.
        $this->assertGreaterThan(90, $held);
        $this->assertLessThan(190, $held);
        $this->assertSame($chemistry->inHoldout(3, 9), $chemistry->inHoldout(9, 3));
    }

    public function test_risky_accounts_do_not_teach_the_model(): void
    {
        $this->world($this->oppositesClick());
        $clean = app(Chemistry::class)->fit()['labelled'];

        $this->men[0]->forceFill(['risk_score' => 40])->save();
        $this->women[0]->forceFill(['account_status' => User::STATUS_BANNED])->save();

        // Each of them was in 10 of the 300 matches, one of which was with each other.
        $this->assertSame($clean - 19, app(Chemistry::class)->fit()['labelled']);
    }

    public function test_the_reason_is_shown_only_when_enabled_and_never_for_hidden_activity(): void
    {
        $this->world($this->oppositesClick());
        $this->artisan('frinder:chemistry')->assertSuccessful();
        config(['frinder.chemistry.ranking' => true]);
        [$man, $opposite] = $this->strangers(false, true);
        $reasons = fn () => app(DiscoveryService::class)->deck($man->fresh(), null, 50)['items']
            ->firstWhere('id', $opposite->id)->match_insight['reasons'];

        $this->assertNotContains('Your chat styles tend to click', $reasons());

        config(['frinder.chemistry.explain' => true]);
        $this->assertContains('Your chat styles tend to click', $reasons());

        $opposite->forceFill(['privacy_prefs' => ['hide_activity' => true]])->save();
        $this->assertNotContains('Your chat styles tend to click', $reasons());
    }
}
