<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MatchRecord;
use App\Models\User;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RealtimeTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private User $her;

    private Conversation $conversation;

    /** @var list<array{channels: list<string>, event: string, payload: array}> */
    private array $published = [];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->me = $this->man();
        $this->her = $this->woman();
        $this->conversation = MatchRecord::between($this->me->id, $this->her->id)->conversation;

        // Record what would be published to Ably.
        $spy = new class($this->published) extends Broadcaster
        {
            public function __construct(private array &$log) {}

            public function auth($request) {}

            public function validAuthenticationResponse($request, $result) {}

            public function broadcast(array $channels, $event, array $payload = [])
            {
                $this->log[] = [
                    'channels' => array_map('strval', $channels),
                    'event' => $event,
                    'payload' => collect($payload)->except('socket')->all(),
                ];
            }
        };

        Broadcast::extend('spy', fn () => $spy);
        config(['broadcasting.connections.spy' => ['driver' => 'spy'], 'broadcasting.default' => 'spy']);
    }

    private function published(string $event): array
    {
        return array_values(array_filter($this->published, fn ($p) => $p['event'] === $event));
    }

    private function useAbly(): void
    {
        config([
            'broadcasting.default' => 'ably',
            'broadcasting.connections.ably.key' => 'appId.keyId:not-a-real-secret',
        ]);
    }

    public function test_token_endpoint_says_when_ably_is_not_configured(): void
    {
        config(['broadcasting.default' => 'ably', 'broadcasting.connections.ably.key' => null]);
        Sanctum::actingAs($this->me);

        $this->postJson('/api/realtime/token')->assertStatus(503)->assertJsonPath('code', 'realtime_disabled');
    }

    public function test_token_only_lets_you_subscribe_to_your_own_channel(): void
    {
        $this->useAbly();
        Sanctum::actingAs($this->me);

        $response = $this->postJson('/api/realtime/token')
            ->assertOk()
            ->assertJsonPath('channel', "private:user.{$this->me->id}")
            ->assertJsonPath('token_request.keyName', 'appId.keyId')
            ->assertJsonPath('token_request.clientId', "user-{$this->me->id}");

        $request = $response->json('token_request');
        $this->assertSame(json_encode(["private:user.{$this->me->id}" => ['subscribe']]), $request['capability']);
        $this->assertNotEmpty($request['mac']);
        $this->assertNotEmpty($request['nonce']);
        $this->assertSame(3600000, $request['ttl']);
        $this->assertStringNotContainsString('not-a-real-secret', $response->getContent());
    }

    public function test_unverified_accounts_get_no_token(): void
    {
        $this->useAbly();
        Sanctum::actingAs($this->man(['email_verified_at' => null]));

        $this->postJson('/api/realtime/token')->assertForbidden();
    }

    public function test_an_ably_connection_without_a_key_never_breaks_sending(): void
    {
        config(['broadcasting.default' => 'ably', 'broadcasting.connections.ably.key' => '']);
        Sanctum::actingAs($this->me);

        $this->postJson("/api/conversations/{$this->conversation->id}/messages", ['body' => 'Hi'])->assertCreated();
    }

    public function test_a_new_message_reaches_both_people_live(): void
    {
        Sanctum::actingAs($this->me);
        $id = $this->postJson("/api/conversations/{$this->conversation->id}/messages", [
            'body' => 'Hello!',
            'client_id' => 'abc-123',
        ])->assertCreated()->json('data.id');

        [$event] = $this->published('message.sent');
        $this->assertEqualsCanonicalizing(
            ["private-user.{$this->me->id}", "private-user.{$this->her->id}"],
            $event['channels']
        );
        $this->assertSame($id, $event['payload']['id']);
        $this->assertSame('Hello!', $event['payload']['body']);
        $this->assertSame('abc-123', $event['payload']['client_id']);
        $this->assertSame($this->conversation->id, $event['payload']['conversation_id']);
    }

    public function test_typing_goes_only_to_the_other_person(): void
    {
        Sanctum::actingAs($this->me);
        $this->postJson("/api/conversations/{$this->conversation->id}/typing")->assertOk();

        [$event] = $this->published('user.typing');
        $this->assertSame(["private-user.{$this->her->id}"], $event['channels']);
        $this->assertSame(['conversation_id' => $this->conversation->id, 'user_id' => $this->me->id], $event['payload']);
    }

    public function test_reading_sends_a_receipt_to_the_sender_once(): void
    {
        Sanctum::actingAs($this->me);
        $id = $this->postJson("/api/conversations/{$this->conversation->id}/messages", ['body' => 'Hi'])->json('data.id');

        Sanctum::actingAs($this->her);
        $this->postJson("/api/conversations/{$this->conversation->id}/read")->assertOk();
        $this->postJson("/api/conversations/{$this->conversation->id}/read")->assertOk(); // nothing new

        $receipts = $this->published('messages.read');
        $this->assertCount(1, $receipts);
        $this->assertSame(["private-user.{$this->me->id}"], $receipts[0]['channels']);
        $this->assertSame($id, $receipts[0]['payload']['last_read_id']);
    }

    public function test_a_mutual_like_announces_the_match_to_both(): void
    {
        $a = $this->man();
        $b = $this->woman();

        Sanctum::actingAs($b);
        $this->postJson('/api/swipes', ['user_id' => $a->id, 'type' => 'like'])->assertOk();
        $this->assertSame([], $this->published('match.created'));

        Sanctum::actingAs($a);
        $this->postJson('/api/swipes', ['user_id' => $b->id, 'type' => 'like'])->assertOk()->assertJsonPath('matched', true);

        [$event] = $this->published('match.created');
        $this->assertEqualsCanonicalizing(["private-user.{$a->id}", "private-user.{$b->id}"], $event['channels']);
        $this->assertNotNull($event['payload']['conversation_id']);
    }

    public function test_unmatching_and_blocking_close_the_chat_live(): void
    {
        Sanctum::actingAs($this->me);
        $match = $this->conversation->match;
        $this->deleteJson("/api/matches/{$match->id}")->assertNoContent();

        [$event] = $this->published('match.removed');
        $this->assertEqualsCanonicalizing(["private-user.{$this->me->id}", "private-user.{$this->her->id}"], $event['channels']);
        $this->assertSame(['match_id' => $match->id, 'conversation_id' => $this->conversation->id], $event['payload']);

        $other = $this->woman();
        $second = MatchRecord::between($this->me->id, $other->id);
        $this->postJson('/api/blocks', ['user_id' => $other->id])->assertSuccessful();

        $this->assertCount(2, $this->published('match.removed'));
        $this->assertSame($second->id, $this->published('match.removed')[1]['payload']['match_id']);
    }
}
