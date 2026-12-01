<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MatchOutcome;
use App\Models\MatchRecord;
use App\Models\Message;
use App\Models\User;
use App\Services\AccountService;
use App\Services\ConversationOutcomes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OutcomeTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private User $her;

    private MatchRecord $match;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->me = $this->man();
        $this->her = $this->woman();
        $this->match = MatchRecord::between($this->me->id, $this->her->id);
        $this->conversation = $this->match->conversation;
    }

    /** A message sent `$minute` minutes after noon UTC today. */
    private function say(User $from, string $body, int $minute, ?array $flags = null): Message
    {
        $message = $this->conversation->messages()->create(['sender_id' => $from->id, 'body' => $body, 'safety_flags' => $flags]);
        $message->forceFill(['created_at' => now()->utc()->startOfDay()->addHours(12)->addMinutes($minute)])->saveQuietly();

        return $message;
    }

    /** Three messages each, taking turns: enough to count as a real conversation. */
    private function realConversation(): void
    {
        foreach (range(0, 5) as $i) {
            $this->say($i % 2 ? $this->her : $this->me, "message {$i}", $i * 5);
        }
    }

    private function outcome(): MatchOutcome
    {
        return MatchOutcome::sole();
    }

    private function assertHoldsNoText(MatchOutcome $outcome): void
    {
        $this->assertStringNotContainsString('secret', json_encode($outcome->getAttributes()));
    }

    public function test_a_conversation_is_summarised_in_numbers(): void
    {
        $this->say($this->me, 'Hi! How are you?', 0);
        $this->say($this->her, 'Good 😀', 10);
        $this->say($this->her, 'آپ کیسے ہیں؟', 11);
        $this->say($this->me, 'fine', 41);

        $outcome = app(ConversationOutcomes::class)->record($this->match);
        [$mine, $hers] = [$outcome->sideFor($this->me->id), $outcome->sideFor($this->her->id)];

        $this->assertSame(2, $mine['messages']);
        $this->assertSame(20, $mine['chars']);
        $this->assertSame(1, $mine['questions']);
        $this->assertSame(0, $mine['emoji_messages']);
        $this->assertSame(2, $mine['turns']);
        $this->assertEquals(30, $mine['reply_minutes_median']);

        $this->assertSame(2, $hers['messages']);
        $this->assertSame(1, $hers['questions'], 'the Urdu question mark counts');
        $this->assertSame(1, $hers['emoji_messages']);
        $this->assertSame(1, $hers['turns']);
        $this->assertEquals(10, $hers['reply_minutes_median']);
        $this->assertSame(2, $hers['hours'][12]);

        $this->assertSame(2, $outcome->turns);
        $this->assertSame($this->me->id, $outcome->first_sender_id);
        $this->assertNull($outcome->resonant_at, 'two messages each is not a real conversation yet');
        $this->assertTrue($outcome->complete);
    }

    public function test_a_real_conversation_needs_both_people_taking_turns(): void
    {
        $outcomes = app(ConversationOutcomes::class);

        foreach (range(0, 7) as $i) {
            $this->say($this->me, "anyone there {$i}", $i);
        }
        $this->assertNull($outcomes->record($this->match)->resonant_at, 'one person talking to themselves');

        $this->say($this->her, 'sorry, hi', 20);
        $this->say($this->me, 'hey', 21);
        $this->say($this->her, 'how was your day', 22);
        $this->say($this->me, 'good', 23);
        $this->assertNull($outcomes->record($this->match)->resonant_at, 'she has only written twice');

        $last = $this->say($this->her, 'nice', 24);
        $this->assertTrue($outcomes->record($this->match)->resonant_at->equalTo($last->created_at));
    }

    public function test_swapping_contact_details_counts_once_both_have_written(): void
    {
        $outcomes = app(ConversationOutcomes::class);

        $this->say($this->me, 'call me', 0, ['phone']);
        $this->assertNull($outcomes->record($this->match)->resonant_at, 'a number sent into silence is not a conversation');

        $reply = $this->say($this->her, 'ok will do', 5);
        $outcome = $outcomes->record($this->match);

        $this->assertTrue($outcome->contact_exchanged);
        $this->assertTrue($outcome->resonant_at->equalTo($reply->created_at));
    }

    public function test_unmatching_keeps_the_numbers_and_deletes_the_text(): void
    {
        $this->say($this->me, 'my secret', 0);
        $this->say($this->her, 'another secret', 3);

        Sanctum::actingAs($this->me);
        $this->deleteJson("/api/matches/{$this->match->id}")->assertNoContent();

        $this->assertDatabaseCount('messages', 0);
        $outcome = $this->outcome();
        $this->assertSame(MatchOutcome::ENDED_UNMATCH, $outcome->ended_reason);
        $this->assertSame($this->me->id, $outcome->ended_by);
        $this->assertNotNull($outcome->ended_at);
        $this->assertSame(1, $outcome->sideFor($this->me->id)['messages']);
        $this->assertSame(1, $outcome->sideFor($this->her->id)['messages']);
        $this->assertHoldsNoText($outcome);
    }

    public function test_blocking_and_reporting_record_why_the_match_ended(): void
    {
        $this->say($this->her, 'hello', 0);

        Sanctum::actingAs($this->me);
        $this->postJson('/api/blocks', ['user_id' => $this->her->id])->assertCreated();

        $this->assertDatabaseCount('matches', 0);
        $this->assertSame(MatchOutcome::ENDED_BLOCK, $this->outcome()->ended_reason);
        $this->assertSame($this->me->id, $this->outcome()->ended_by);

        $other = $this->woman();
        MatchRecord::between($this->me->id, $other->id);
        $this->postJson('/api/reports', ['user_id' => $other->id, 'reason' => 'spam'])->assertCreated();

        $this->assertSame(MatchOutcome::ENDED_REPORT, MatchOutcome::where('user_two_id', $other->id)->sole()->ended_reason);
    }

    public function test_deleting_an_account_closes_its_matches_and_purging_erases_the_rows(): void
    {
        $this->say($this->me, 'hi', 0);

        app(AccountService::class)->delete($this->me);

        $this->assertSame(MatchOutcome::ENDED_ACCOUNT_DELETED, $this->outcome()->ended_reason);

        app(AccountService::class)->purge($this->me->fresh());

        $this->assertDatabaseCount('match_outcomes', 0);
    }

    public function test_any_other_way_of_deleting_a_match_is_still_captured(): void
    {
        $this->say($this->me, 'hi', 0);

        $this->match->delete();

        $this->assertSame(MatchOutcome::ENDED_UNKNOWN, $this->outcome()->ended_reason);
        $this->assertSame(1, $this->outcome()->sideFor($this->me->id)['messages']);
    }

    public function test_the_nightly_sync_updates_changed_conversations_and_prunes_old_rows(): void
    {
        $this->artisan('frinder:chemistry --sync-only')->assertSuccessful();
        $this->assertSame(0, $this->outcome()->sideFor($this->me->id)['messages']);

        $this->travel(1)->hours();
        $message = $this->say($this->me, 'hi', 0);
        $this->conversation->forceFill(['last_message_at' => now()])->save();
        $message->forceFill(['created_at' => now()])->saveQuietly();

        $this->artisan('frinder:chemistry --sync-only')->assertSuccessful();
        $this->assertSame(1, $this->outcome()->sideFor($this->me->id)['messages']);

        // A year after the conversation ended, the numbers go too.
        $this->match->delete();
        $this->travel(config('frinder.chemistry.retention_days') + 1)->days();
        $this->artisan('frinder:chemistry --sync-only')->assertSuccessful();

        $this->assertDatabaseCount('match_outcomes', 0);
    }

    public function test_the_label_waits_for_the_horizon_and_respects_how_things_ended(): void
    {
        $outcomes = app(ConversationOutcomes::class);
        $horizon = config('frinder.chemistry.horizon_days');
        $make = fn (array $attributes) => new MatchOutcome(array_merge([
            'user_one_id' => $this->me->id, 'user_two_id' => $this->her->id, 'complete' => true,
            'matched_at' => now()->subDays($horizon + 5),
        ], $attributes));

        $this->assertNull($outcomes->label($make(['matched_at' => now()->subDays(2)])), 'too early to say');
        $this->assertNull(
            $outcomes->label($make(['matched_at' => now()->subDays(2), 'resonant_at' => now()->subDay()])),
            'an early success waits too, or recent matches would look better than they are'
        );
        $this->assertFalse($outcomes->label($make([])), 'the horizon passed in silence');
        $this->assertTrue($outcomes->label($make(['resonant_at' => now()->subDays($horizon + 3)])));
        $this->assertFalse($outcomes->label($make(['resonant_at' => now()->subDay()])), 'clicked only after the horizon');

        $ended = fn (string $reason, array $more = []) => $make(['ended_at' => now()->subDays($horizon + 4), 'ended_reason' => $reason, ...$more]);
        $this->assertFalse($outcomes->label($ended(MatchOutcome::ENDED_UNMATCH)));
        $this->assertFalse($outcomes->label($ended(MatchOutcome::ENDED_BLOCK, ['resonant_at' => now()->subDays($horizon + 4)])), 'a block is a failure whatever came before');
        $this->assertNull($outcomes->label($ended(MatchOutcome::ENDED_REPORT)), 'a report is a safety event, not chemistry');
        $this->assertNull($outcomes->label($ended(MatchOutcome::ENDED_ACCOUNT_DELETED)));

        $this->assertNull($outcomes->label($make(['complete' => false, 'resonant_at' => now()->subDays($horizon + 3)])), 'matches older than the log are never learned from');

        // Judged as of an earlier moment, later events haven't happened yet.
        $this->assertNull($outcomes->label($make(['resonant_at' => now()->subDays($horizon + 3)]), now()->subDays($horizon + 4)));
    }

    public function test_the_data_export_includes_conversation_statistics(): void
    {
        $this->realConversation();
        app(ConversationOutcomes::class)->record($this->match);

        Sanctum::actingAs($this->me);
        $this->getJson('/api/account/export')
            ->assertOk()
            ->assertJsonPath('conversation_statistics.0.user_id', $this->her->id)
            ->assertJsonPath('conversation_statistics.0.you.messages', 3);
    }
}
