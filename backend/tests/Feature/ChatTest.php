<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\Conversation;
use App\Models\MatchRecord;
use App\Models\User;
use App\Notifications\NewMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private User $her;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->me = $this->man();
        $this->her = $this->woman();
        $this->conversation = MatchRecord::between($this->me->id, $this->her->id)->conversation;
    }

    private function send(string $body, ?string $clientId = null)
    {
        return $this->postJson("/api/conversations/{$this->conversation->id}/messages", array_filter([
            'body' => $body,
            'client_id' => $clientId,
        ]));
    }

    public function test_messages_flow_between_the_two_people(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->me);

        $this->send('Hey there!')->assertCreated()->assertJsonPath('data.is_mine', true)->assertJsonPath('warning', null);
        Notification::assertSentTo($this->her, NewMessage::class);

        Sanctum::actingAs($this->her);
        $this->getJson('/api/conversations/unread')->assertOk()->assertJsonPath('unread', 1);
        $this->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.unread_count', 1)
            ->assertJsonPath('data.0.user.id', $this->me->id)
            ->assertJsonPath('data.0.last_message.body', 'Hey there!');

        $this->getJson("/api/conversations/{$this->conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.is_mine', false)
            ->assertJsonPath('meta.can_send', true);

        $this->postJson("/api/conversations/{$this->conversation->id}/read")->assertOk()->assertJsonPath('marked', 1);
        $this->getJson('/api/conversations/unread')->assertJsonPath('unread', 0);

        Sanctum::actingAs($this->me);
        $first = $this->getJson("/api/conversations/{$this->conversation->id}/messages")->json('data.0.id');
        $this->getJson("/api/conversations/{$this->conversation->id}/messages")->assertJsonPath('meta.last_read_id', $first);
    }

    public function test_retries_with_the_same_client_id_do_not_duplicate(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->me);

        $id = $this->send('Hello', 'abc-123')->assertCreated()->json('data.id');
        $this->send('Hello', 'abc-123')->assertOk()->assertJsonPath('data.id', $id);

        $this->assertSame(1, $this->conversation->messages()->count());
    }

    public function test_polling_with_after_and_paging_with_before(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->me);
        $ids = collect(range(1, 5))->map(fn ($i) => $this->send("m{$i}")->json('data.id'));

        $this->getJson("/api/conversations/{$this->conversation->id}/messages?after={$ids[2]}")
            ->assertJsonCount(2, 'data');

        $this->getJson("/api/conversations/{$this->conversation->id}/messages?limit=2")
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.has_more', true)
            ->assertJsonPath('data.0.body', 'm5');

        $this->getJson("/api/conversations/{$this->conversation->id}/messages?before={$ids[1]}")
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.body', 'm1');
    }

    public function test_outsiders_cannot_read_or_write(): void
    {
        Sanctum::actingAs($this->woman());

        $this->getJson("/api/conversations/{$this->conversation->id}/messages")->assertForbidden();
        $this->send('hi')->assertForbidden();
    }

    public function test_blocked_pairs_cannot_message(): void
    {
        Block::create(['blocker_id' => $this->her->id, 'blocked_id' => $this->me->id]);
        Sanctum::actingAs($this->me);

        $this->send('hello?')->assertForbidden();
    }

    public function test_links_and_contact_details_get_a_warning_then_a_throttle(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->me);

        $this->send('add me on insta, www.example.com')->assertCreated()->assertJsonPath('warning', fn ($w) => $w !== null);

        foreach (range(1, 4) as $i) {
            $this->send("call me +92 300 123456{$i}")->assertCreated();
        }

        $this->send('my email is a@b.co')->assertStatus(429);
        $this->send('ok, normal message')->assertCreated();
    }

    public function test_messages_have_a_length_limit(): void
    {
        Sanctum::actingAs($this->me);
        $this->send(str_repeat('a', 2001))->assertUnprocessable();
    }

    public function test_typing_indicator_is_visible_to_the_other_person(): void
    {
        Sanctum::actingAs($this->her);
        $this->postJson("/api/conversations/{$this->conversation->id}/typing")->assertOk();

        Sanctum::actingAs($this->me);
        $this->getJson("/api/conversations/{$this->conversation->id}/messages")->assertJsonPath('meta.typing', true);

        $this->travel(6)->seconds();
        $this->getJson("/api/conversations/{$this->conversation->id}/messages")->assertJsonPath('meta.typing', false);
    }

    public function test_unmatch_removes_the_conversation_for_both(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->me);
        $this->send('hi');
        $match = $this->conversation->match;

        Sanctum::actingAs($this->woman());
        $this->deleteJson("/api/matches/{$match->id}")->assertForbidden();

        Sanctum::actingAs($this->me);
        $this->deleteJson("/api/matches/{$match->id}")->assertNoContent();

        $this->assertDatabaseMissing('matches', ['id' => $match->id]);
        $this->assertDatabaseMissing('conversations', ['id' => $this->conversation->id]);
        $this->assertDatabaseCount('messages', 0);

        Sanctum::actingAs($this->her);
        $this->getJson('/api/conversations')->assertJsonCount(0, 'data');
        $ids = collect($this->getJson('/api/discover')->json('data'))->pluck('id');
        $this->assertNotContains($this->me->id, $ids);
    }

    public function test_matches_list_includes_conversation_summary(): void
    {
        Notification::fake();
        Sanctum::actingAs($this->her);
        $this->send('hey you');

        Sanctum::actingAs($this->me);
        $this->getJson('/api/matches')
            ->assertOk()
            ->assertJsonPath('data.0.conversation_id', $this->conversation->id)
            ->assertJsonPath('data.0.unread_count', 1)
            ->assertJsonPath('data.0.last_message.body', 'hey you');
    }
}
