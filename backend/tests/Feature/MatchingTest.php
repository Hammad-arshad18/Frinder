<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\Swipe;
use App\Models\User;
use App\Models\UserSignal;
use App\Services\MatchingMetrics;
use App\Services\MatchScorer;
use App\Services\MatchSignals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MatchingTest extends TestCase
{
    use RefreshDatabase;

    /** Identical-looking profiles so only the thing under test differs. */
    private function plainWoman(array $attributes = []): User
    {
        return $this->woman(array_merge([
            'interests' => ['Reading'],
            'relationship_goal' => null,
            'last_active_at' => now()->subHour(),
            'created_at' => now()->subMonth(),
        ], $attributes));
    }

    private function deck(): array
    {
        return $this->getJson('/api/discover?limit=50')->assertOk()->json('data');
    }

    private function swipe(User $from, User $to, string $type, int $minutesAgo = 60): Swipe
    {
        $swipe = Swipe::create(['swiper_id' => $from->id, 'swiped_id' => $to->id, 'type' => $type]);
        $at = now()->subMinutes($minutesAgo);
        $swipe->forceFill(['created_at' => $at, 'updated_at' => $at])->saveQuietly();

        return $swipe;
    }

    public function test_people_who_already_passed_on_me_never_appear(): void
    {
        $me = $this->man(['interests' => ['Reading']]);
        $passedOnMe = $this->plainWoman();
        $stranger = $this->plainWoman();
        $this->swipe($passedOnMe, $me, Swipe::PASS);

        Sanctum::actingAs($me);

        $this->assertSame([$stranger->id], array_column($this->deck(), 'id'));
    }

    public function test_someone_who_already_likes_me_comes_first_and_says_so(): void
    {
        $me = $this->man(['interests' => ['Reading']]);
        $stranger = $this->plainWoman();
        $fan = $this->plainWoman();
        $this->swipe($fan, $me, Swipe::LIKE);

        Sanctum::actingAs($me);
        $deck = $this->deck();

        $this->assertSame([$fan->id, $stranger->id], array_column($deck, 'id'));
        $this->assertTrue($deck[0]['match']['likes_you']);
        $this->assertFalse($deck[1]['match']['likes_you']);
    }

    public function test_shared_interests_and_goals_rank_higher_and_explain_themselves(): void
    {
        $me = $this->man(['interests' => ['Hiking', 'Coffee', 'Jazz'], 'relationship_goal' => 'long_term']);
        $kindred = $this->plainWoman(['interests' => ['Hiking', 'Coffee'], 'relationship_goal' => 'long_term']);
        $opposite = $this->plainWoman(['interests' => ['Gaming'], 'relationship_goal' => 'short_term']);

        Sanctum::actingAs($me);
        $deck = $this->deck();

        $this->assertSame([$kindred->id, $opposite->id], array_column($deck, 'id'));
        $this->assertSame(['You both like Hiking and Coffee', 'You both want a long-term relationship'], $deck[0]['match']['reasons']);
        $this->assertSame([], $deck[1]['match']['reasons']);
        $this->assertGreaterThan($deck[1]['match']['score'], $deck[0]['match']['score']);
    }

    public function test_it_learns_what_you_actually_like(): void
    {
        $me = $this->man(['interests' => ['Reading']]);

        // I say yes to climbers and no to gamers, whatever my profile claims.
        foreach (range(1, 12) as $i) {
            $this->swipe($me, $this->plainWoman(['interests' => ['Climbing']]), Swipe::LIKE, 200 + $i);
            $this->swipe($me, $this->plainWoman(['interests' => ['Gaming']]), Swipe::PASS, 300 + $i);
        }

        $climber = $this->plainWoman(['interests' => ['Climbing']]);
        $gamer = $this->plainWoman(['interests' => ['Gaming']]);

        $taste = app(MatchSignals::class)->taste($me);
        $this->assertGreaterThan(0.3, $taste['interests']['Climbing']);
        $this->assertLessThan(-0.3, $taste['interests']['Gaming']);

        Sanctum::actingAs($me);
        $this->assertSame([$climber->id, $gamer->id], array_column($this->deck(), 'id'));
    }

    public function test_people_who_reply_rank_higher_than_people_who_dont(): void
    {
        $me = $this->man(['interests' => ['Reading']]);
        $ghost = $this->plainWoman(['last_active_at' => now()->subDays(10)]);
        $talker = $this->plainWoman(['last_active_at' => now()->subMinutes(5)]);

        UserSignal::create(['user_id' => $ghost->id, 'like_rate' => 0.4, 'reply_rate' => 0.2, 'reply_minutes' => 2000, 'computed_at' => now()]);
        UserSignal::create(['user_id' => $talker->id, 'like_rate' => 0.4, 'reply_rate' => 0.9, 'reply_minutes' => 20, 'computed_at' => now()]);

        Sanctum::actingAs($me);
        $deck = $this->deck();

        $this->assertSame([$talker->id, $ghost->id], array_column($deck, 'id'));
        $this->assertContains('Usually replies within an hour', $deck[0]['match']['reasons']);
    }

    public function test_full_profile_includes_why_you_might_click(): void
    {
        $me = $this->man(['interests' => ['Jazz']]);
        $her = $this->plainWoman(['interests' => ['Jazz']]);

        Sanctum::actingAs($me);
        $this->getJson("/api/users/{$her->id}")->assertOk()->assertJsonPath('data.match.reasons.0', 'You both like Jazz');
        $this->getJson("/api/users/{$me->id}")->assertOk()->assertJsonMissingPath('data.match');
    }

    public function test_risk_limited_people_are_hidden_from_decks_and_likes(): void
    {
        $me = $this->man(['interests' => ['Reading']]);
        $risky = $this->plainWoman(['risk_score' => 0]);
        $risky->forceFill(['risk_score' => 55])->save();
        $watched = $this->plainWoman();
        $watched->forceFill(['risk_score' => 35])->save();
        $fine = $this->plainWoman();
        $this->swipe($risky, $me, Swipe::LIKE);

        Sanctum::actingAs($me);

        // Watched accounts still show, just lower.
        $this->assertSame([$fine->id, $watched->id], array_column($this->deck(), 'id'));
        $this->getJson('/api/likes')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_goal_fit_is_symmetric_and_sensible(): void
    {
        $scorer = app(MatchScorer::class);

        $this->assertSame($scorer->goalFit('long_term', 'short_term'), $scorer->goalFit('short_term', 'long_term'));
        $this->assertGreaterThan($scorer->goalFit('long_term', 'short_term_open'), $scorer->goalFit('long_term', 'long_term_open'));
        $this->assertLessThan(0, $scorer->goalFit('long_term', 'short_term'));
        $this->assertSame(0.0, $scorer->goalFit(null, 'friends'));
    }

    public function test_backtest_scores_a_learnable_pattern_well(): void
    {
        $men = collect(range(1, 6))->map(fn () => $this->man(['interests' => ['Reading']]));
        $women = collect(range(1, 30))->map(fn ($i) => $this->plainWoman([
            'interests' => [$i % 2 ? 'Climbing' : 'Gaming'],
        ]));

        // Every man likes the climbers and passes on the gamers, one swipe a minute.
        $minute = 1000;
        foreach ($women as $woman) {
            foreach ($men as $man) {
                $this->swipe($man, $woman, in_array('Climbing', $woman->interests) ? Swipe::LIKE : Swipe::PASS, $minute--);
            }
        }

        $result = app(MatchingMetrics::class)->backtest(0.2);

        $this->assertSame(36, $result['test']);
        $this->assertGreaterThan(0.9, $result['like_auc']);
        $this->assertSame(1.0, $result['like_top_quarter_rate']);

        $this->artisan('frinder:evaluate-matching')->assertSuccessful();
    }

    public function test_live_metrics_count_two_way_conversations(): void
    {
        $me = $this->man();
        $her = $this->woman();
        $other = $this->woman();

        $this->swipe($me, $her, Swipe::LIKE);
        $this->swipe($her, $me, Swipe::LIKE);
        $this->swipe($me, $other, Swipe::LIKE);

        $conversation = MatchRecord::between($me->id, $her->id)->conversation;
        $conversation->messages()->create(['sender_id' => $me->id, 'body' => 'Hi']);
        $conversation->messages()->create(['sender_id' => $her->id, 'body' => 'Hey!']);

        $live = app(MatchingMetrics::class)->live();

        $this->assertSame(3, $live['likes_sent']);
        $this->assertSame(round(2 / 3, 4), $live['like_to_match_rate']);
        $this->assertSame(1.0, $live['connected_rate']);
    }
}
