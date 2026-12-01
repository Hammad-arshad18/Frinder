<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\Conversation;
use App\Models\MatchRecord;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SpiesOnBroadcasts;
use Tests\TestCase;

class ReactionTest extends TestCase
{
    use RefreshDatabase, SpiesOnBroadcasts;

    private User $me;

    private User $her;

    private Conversation $conversation;

    private Message $hers;

    private Message $mine;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->spyOnBroadcasts();

        $this->me = $this->man();
        $this->her = $this->woman();
        $this->conversation = MatchRecord::between($this->me->id, $this->her->id)->conversation;
        $this->hers = $this->conversation->messages()->create(['sender_id' => $this->her->id, 'body' => 'Hey you']);
        $this->mine = $this->conversation->messages()->create(['sender_id' => $this->me->id, 'body' => 'Hi!']);
    }

    private function react(Message $message, mixed $reaction, ?Conversation $conversation = null): TestResponse
    {
        $conversation ??= $this->conversation;

        return $this->postJson("/api/conversations/{$conversation->id}/messages/{$message->id}/reaction", ['reaction' => $reaction]);
    }

    public function test_reacting_to_their_message_returns_the_message_and_broadcasts(): void
    {
        Sanctum::actingAs($this->me);

        $this->react($this->hers, '❤️')
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $this->hers->id,
                'conversation_id' => $this->conversation->id,
                'sender_id' => $this->her->id,
                'is_mine' => false,
                'body' => 'Hey you',
                'reaction' => '❤️',
                'safety_notice' => null,
                'read_at' => null,
                'created_at' => $this->hers->created_at->toIso8601String(),
            ]]);

        $this->assertSame('❤️', $this->hers->fresh()->reaction);

        [$event] = $this->published('message.reacted');
        $this->assertEqualsCanonicalizing(["private-user.{$this->me->id}", "private-user.{$this->her->id}"], $event['channels']);
        $this->assertSame([
            'conversation_id' => $this->conversation->id,
            'message_id' => $this->hers->id,
            'reaction' => '❤️',
            'user_id' => $this->me->id,
        ], $event['payload']);
    }

    public function test_every_allowed_reaction_works_and_null_removes_it(): void
    {
        Sanctum::actingAs($this->me);

        foreach (Message::REACTIONS as $emoji) {
            $this->react($this->hers, $emoji)->assertOk()->assertJsonPath('data.reaction', $emoji);
        }

        $this->react($this->hers, null)->assertOk()->assertJsonPath('data.reaction', null);
        $this->assertNull($this->hers->fresh()->reaction);

        $last = collect($this->published('message.reacted'))->last();
        $this->assertNull($last['payload']['reaction']);
    }

    public function test_unknown_or_missing_reactions_are_rejected(): void
    {
        Sanctum::actingAs($this->me);

        foreach (['💩', 'like', '❤', 5, ['❤️']] as $bad) {
            $this->react($this->hers, $bad)->assertUnprocessable()->assertJsonValidationErrors('reaction');
        }

        $this->postJson("/api/conversations/{$this->conversation->id}/messages/{$this->hers->id}/reaction", [])
            ->assertUnprocessable()->assertJsonValidationErrors('reaction');

        $this->assertNull($this->hers->fresh()->reaction);
        $this->assertSame([], $this->published('message.reacted'));
    }

    public function test_you_cannot_react_to_your_own_message(): void
    {
        Sanctum::actingAs($this->me);

        $this->react($this->mine, '🔥')
            ->assertUnprocessable()
            ->assertJsonPath('message', "You can't react to your own message.");

        $this->assertNull($this->mine->fresh()->reaction);
    }

    public function test_outsiders_get_403(): void
    {
        Sanctum::actingAs($this->woman());

        $this->react($this->hers, '❤️')->assertForbidden();
        $this->assertNull($this->hers->fresh()->reaction);
    }

    public function test_a_message_from_another_conversation_is_404(): void
    {
        $other = $this->woman();
        $elsewhere = MatchRecord::between($this->me->id, $other->id)->conversation;
        $foreign = $elsewhere->messages()->create(['sender_id' => $other->id, 'body' => 'yo']);

        Sanctum::actingAs($this->me);
        $this->react($foreign, '❤️')->assertNotFound();
        $this->postJson("/api/conversations/{$this->conversation->id}/messages/999999/reaction", ['reaction' => '❤️'])->assertNotFound();
        $this->assertNull($foreign->fresh()->reaction);
    }

    public function test_blocked_pairs_cannot_react(): void
    {
        Block::create(['blocker_id' => $this->her->id, 'blocked_id' => $this->me->id]);
        Sanctum::actingAs($this->me);

        $this->react($this->hers, '❤️')->assertForbidden();
    }

    public function test_unmatched_pairs_cannot_react(): void
    {
        Sanctum::actingAs($this->her);
        $this->deleteJson("/api/matches/{$this->conversation->match_id}")->assertNoContent();

        Sanctum::actingAs($this->me);
        $this->react($this->hers, '❤️')->assertNotFound();
    }

    public function test_reaction_appears_in_every_message_shape(): void
    {
        Sanctum::actingAs($this->me);
        $this->react($this->hers, '😂')->assertOk();

        $this->getJson("/api/conversations/{$this->conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.reaction', null)  // mine, newest
            ->assertJsonPath('data.1.reaction', '😂');

        // Her reply becomes the newest message: last_message carries the key everywhere.
        Sanctum::actingAs($this->her);
        $this->react($this->mine, '👍')->assertOk();
        $sent = $this->postJson("/api/conversations/{$this->conversation->id}/messages", ['body' => 'lol'])
            ->assertCreated()
            ->assertJsonPath('data.reaction', null);
        $this->assertArrayHasKey('reaction', $sent->json('data'));

        [$event] = $this->published('message.sent');
        $this->assertArrayHasKey('reaction', $event['payload']);
        $this->assertNull($event['payload']['reaction']);

        Sanctum::actingAs($this->me);
        $this->react(Message::find($sent->json('data.id')), '🔥')->assertOk();

        $this->getJson('/api/conversations')->assertOk()->assertJsonPath('data.0.last_message.reaction', '🔥');
        $this->getJson("/api/conversations/{$this->conversation->id}")->assertOk()->assertJsonPath('data.last_message.reaction', '🔥');
        $this->getJson('/api/matches')->assertOk()->assertJsonPath('data.0.last_message.reaction', '🔥');
    }
}
