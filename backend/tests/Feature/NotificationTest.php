<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\PushToken;
use App\Models\Swipe;
use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_device_registration_moves_tokens_between_accounts(): void
    {
        $token = 'ExponentPushToken[abc]';

        Sanctum::actingAs($a = $this->man());
        $this->postJson('/api/devices', ['token' => $token, 'platform' => 'ios'])->assertCreated();
        $this->postJson('/api/devices', ['token' => 'nope', 'platform' => 'ios'])->assertUnprocessable();

        Sanctum::actingAs($b = $this->woman());
        $this->postJson('/api/devices', ['token' => $token, 'platform' => 'ios'])->assertCreated();

        $this->assertSame($b->id, PushToken::firstWhere('token', $token)->user_id);

        $this->deleteJson('/api/devices', ['token' => $token])->assertNoContent();
        $this->assertDatabaseCount('push_tokens', 0);
    }

    public function test_a_new_match_pushes_and_lands_in_the_inbox(): void
    {
        Http::fake([ExpoPushChannel::ENDPOINT => Http::response(['data' => [['status' => 'ok']]])]);

        $me = $this->man();
        $her = $this->woman();
        $her->pushTokens()->create(['token' => 'ExponentPushToken[her]', 'platform' => 'android']);
        Swipe::create(['swiper_id' => $her->id, 'swiped_id' => $me->id, 'type' => 'like']);

        Sanctum::actingAs($me);
        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'like'])->assertJsonPath('matched', true);

        Http::assertSent(fn ($req) => $req[0]['to'] === 'ExponentPushToken[her]' && $req[0]['data']['kind'] === 'match');

        Sanctum::actingAs($her);
        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('meta.unread', 1)
            ->assertJsonPath('data.0.kind', 'match');

        $this->postJson('/api/notifications/read-all')->assertJsonPath('unread', 0);
    }

    public function test_message_pushes_respect_preferences_and_are_batched(): void
    {
        Http::fake([ExpoPushChannel::ENDPOINT => Http::response(['data' => [['status' => 'ok']]])]);

        $me = $this->man();
        $her = $this->woman();
        $her->pushTokens()->create(['token' => 'ExponentPushToken[her]', 'platform' => 'ios']);
        $conversation = MatchRecord::between($me->id, $her->id)->conversation;

        Sanctum::actingAs($me);
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'one'])->assertCreated();
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'two'])->assertCreated();
        Http::assertSentCount(1); // second message batched

        $this->assertSame(2, $her->unreadNotifications()->count());

        $her->update(['notification_prefs' => ['messages' => false]]);
        $this->travel(6)->minutes();
        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'three'])->assertCreated();
        Http::assertSentCount(1);
    }

    public function test_quiet_hours_suppress_push(): void
    {
        $her = $this->woman([
            'timezone' => 'Asia/Karachi',
            'notification_prefs' => ['quiet_hours_start' => 22, 'quiet_hours_end' => 7],
        ]);

        $this->travelTo(now()->setTimezone('Asia/Karachi')->setTime(23, 30));
        $this->assertTrue($her->inQuietHours());

        $this->travelTo(now()->setTimezone('Asia/Karachi')->setTime(12, 0));
        $this->assertFalse($her->inQuietHours());
    }

    public function test_dead_tokens_are_pruned(): void
    {
        Http::fake([ExpoPushChannel::ENDPOINT => Http::response(['data' => [['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]]])]);

        $me = $this->man();
        $her = $this->woman();
        $her->pushTokens()->create(['token' => 'ExponentPushToken[dead]', 'platform' => 'ios']);
        Swipe::create(['swiper_id' => $her->id, 'swiped_id' => $me->id, 'type' => 'like']);

        Sanctum::actingAs($me);
        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'like']);

        $this->assertDatabaseCount('push_tokens', 0);
    }
}
