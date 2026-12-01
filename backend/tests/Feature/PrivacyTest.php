<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\Swipe;
use App\Models\User;
use App\Notifications\NewMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SpiesOnBroadcasts;
use Tests\TestCase;

class PrivacyTest extends TestCase
{
    use RefreshDatabase, SpiesOnBroadcasts;

    private function privacy(User $user, array $settings): void
    {
        Sanctum::actingAs($user);
        $this->putJson('/api/profile', ['privacy' => $settings])->assertOk();
    }

    public function test_privacy_defaults_are_open_and_only_the_owner_sees_them(): void
    {
        Sanctum::actingAs($this->man());

        $this->getJson('/api/profile')->assertOk()->assertJsonPath('data.privacy', [
            'hide_distance' => false,
            'hide_age' => false,
            'hide_activity' => false,
            'read_receipts' => true,
            'incognito' => false,
        ]);
    }

    public function test_hidden_age_distance_and_activity_are_withheld_from_others_only(): void
    {
        $me = $this->man();
        $her = $this->woman(['last_active_at' => now()]);

        Sanctum::actingAs($me);
        $this->getJson("/api/users/{$her->id}")
            ->assertJsonPath('data.age', 26)
            ->assertJsonPath('data.recently_active', true)
            ->assertJsonPath('data.distance_km', fn ($km) => is_int($km));

        $this->privacy($her, ['hide_age' => true, 'hide_distance' => true, 'hide_activity' => true]);
        $this->getJson('/api/profile')->assertJsonPath('data.age', 26)->assertJsonPath('data.recently_active', true);

        Sanctum::actingAs($me);
        $this->getJson("/api/users/{$her->id}")
            ->assertJsonPath('data.age', null)
            ->assertJsonPath('data.distance_km', null)
            ->assertJsonPath('data.recently_active', false);

        // The deck card obeys the same settings.
        $card = collect($this->getJson('/api/discover')->json('data'))->firstWhere('id', $her->id);
        $this->assertNull($card['age']);
        $this->assertNull($card['distance_km']);
        $this->assertFalse($card['recently_active']);
    }

    public function test_incognito_people_are_only_shown_to_people_they_liked(): void
    {
        $me = $this->man();
        $her = $this->woman();
        $this->privacy($her, ['incognito' => true]);

        Sanctum::actingAs($me);
        $this->assertSame([], $this->getJson('/api/discover')->json('data'));
        $this->getJson("/api/users/{$her->id}")->assertNotFound();

        Swipe::create(['swiper_id' => $her->id, 'swiped_id' => $me->id, 'type' => 'like']);

        $this->getJson('/api/discover')->assertJsonPath('data.0.id', $her->id);
        $this->getJson("/api/users/{$her->id}")->assertOk();
        $this->getJson('/api/likes')->assertJsonPath('data.0.id', $her->id);
    }

    public function test_profiles_cannot_be_read_by_walking_ids(): void
    {
        $me = $this->man();
        $paused = $this->woman(['paused_at' => now()]);
        $unverified = $this->woman(['email_verified_at' => null]);
        $shadow = $this->woman(['account_status' => User::STATUS_SHADOWBANNED]);
        $risky = $this->woman();
        $risky->forceFill(['risk_score' => User::RISK_HIDDEN])->save();
        $pausedMatch = $this->woman(['paused_at' => now()]);
        MatchRecord::between($me->id, $pausedMatch->id);

        Sanctum::actingAs($me);

        foreach ([$paused, $unverified, $shadow, $risky] as $hidden) {
            $this->getJson("/api/users/{$hidden->id}")->assertNotFound();
        }

        // A match stays readable even while that person is paused.
        $this->getJson("/api/users/{$pausedMatch->id}")->assertOk();
        $this->getJson("/api/users/{$me->id}")->assertOk();
    }

    public function test_read_receipts_are_reciprocal(): void
    {
        $this->spyOnBroadcasts();

        $me = $this->man();
        $her = $this->woman();
        $conversation = MatchRecord::between($me->id, $her->id)->conversation;
        $url = "/api/conversations/{$conversation->id}";

        $this->privacy($her, ['read_receipts' => false]);

        Sanctum::actingAs($me);
        $mine = $this->postJson("{$url}/messages", ['body' => 'Hi'])->json('data.id');

        Sanctum::actingAs($her);
        $this->postJson("{$url}/read")->assertOk()->assertJsonPath('marked', 1);
        $theirs = $this->postJson("{$url}/messages", ['body' => 'Hello'])->json('data.id');

        // She read it, the unread count cleared, but nothing tells me so.
        $this->assertSame([], $this->published('messages.read'));
        $this->getJson('/api/conversations/unread')->assertJsonPath('unread', 0);

        Sanctum::actingAs($me);
        $page = $this->getJson("{$url}/messages")->assertOk();
        $page->assertJsonPath('meta.last_read_id', null);
        $this->assertNull(collect($page->json('data'))->firstWhere('id', $mine)['read_at']);

        // And she doesn't get my receipts either.
        $this->postJson("{$url}/read")->assertOk();
        $this->assertSame([], $this->published('messages.read'));

        Sanctum::actingAs($her);
        $page = $this->getJson("{$url}/messages")->assertOk();
        $page->assertJsonPath('meta.last_read_id', null);
        $this->assertNull(collect($page->json('data'))->firstWhere('id', $theirs)['read_at']);
    }

    public function test_push_previews_can_be_turned_off(): void
    {
        $me = $this->man();
        $her = $this->woman(['name' => 'Sana']);
        $conversation = MatchRecord::between($me->id, $her->id)->conversation;
        $message = $conversation->messages()->create(['sender_id' => $her->id, 'body' => 'Dinner on Friday?']);

        $push = (new NewMessage($message))->toExpo($me);
        $this->assertSame('Sana', $push['title']);
        $this->assertSame('Dinner on Friday?', $push['body']);

        Sanctum::actingAs($me);
        $this->putJson('/api/profile', ['notifications' => ['previews' => false]])
            ->assertOk()
            ->assertJsonPath('data.preferences.notifications.previews', false);

        $push = (new NewMessage($message))->toExpo($me->fresh());
        $this->assertSame('Frinder', $push['title']);
        $this->assertSame('You have a new message.', $push['body']);
    }

    public function test_api_responses_are_never_cached(): void
    {
        Sanctum::actingAs($this->man());

        $response = $this->getJson('/api/profile')->assertOk();

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'DENY');
    }

    public function test_export_includes_privacy_filters_and_sessions(): void
    {
        $me = $this->man();
        $this->privacy($me, ['incognito' => true]);

        $export = $this->getJson('/api/account/export')->assertOk();
        $export->assertJsonPath('account.privacy.incognito', true)
            ->assertJsonPath('account.preferences.filters.min_photos', 0)
            ->assertJsonStructure(['sessions']);
    }
}
