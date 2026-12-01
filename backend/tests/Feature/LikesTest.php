<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\MatchRecord;
use App\Models\Swipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\SpiesOnBroadcasts;
use Tests\TestCase;

class LikesTest extends TestCase
{
    use RefreshDatabase, SpiesOnBroadcasts;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->spyOnBroadcasts();
        $this->me = $this->man();
    }

    private function likes(User $liker, string $type = Swipe::LIKE, ?User $liked = null): Swipe
    {
        return Swipe::create(['swiper_id' => $liker->id, 'swiped_id' => ($liked ?? $this->me)->id, 'type' => $type]);
    }

    private function likeIds(): array
    {
        return collect($this->getJson('/api/likes')->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_lists_people_who_liked_me_with_photos_and_flags(): void
    {
        $her = $this->woman();
        $her->photos()->create(['url' => 'https://example.com/ok.jpg', 'position' => 1, 'status' => 'approved']);
        $her->photos()->create(['url' => 'https://example.com/pending.jpg', 'position' => 2, 'status' => 'pending']);
        $swipe = $this->likes($her);

        Sanctum::actingAs($this->me);
        $response = $this->getJson('/api/likes')
            ->assertOk()
            ->assertJsonPath('meta.count', 1)
            ->assertJsonPath('data.0.id', $her->id)
            ->assertJsonPath('data.0.super_liked_you', false)
            ->assertJsonPath('data.0.liked_at', $swipe->updated_at->toIso8601String())
            ->assertJsonPath('data.0.photos', ['https://example.com/ok.jpg'])
            ->assertJsonCount(1, 'data.0.photo_items');

        $card = $response->json('data.0');
        $this->assertArrayHasKey('distance_km', $card);
        $this->assertArrayHasKey('relationship_goal', $card);
        $this->assertArrayNotHasKey('email', $card);
        $this->assertArrayNotHasKey('latitude', $card);
    }

    public function test_super_likes_first_then_most_recent(): void
    {
        $old = $this->woman();
        $new = $this->woman();
        $super = $this->woman();

        $this->travelTo(now()->subHours(3));
        $this->likes($super, Swipe::SUPER_LIKE);
        $this->travelBack();
        $this->travelTo(now()->subHours(2));
        $this->likes($old);
        $this->travelBack();
        $this->likes($new);

        Sanctum::actingAs($this->me);
        $this->assertSame([$super->id, $new->id, $old->id], $this->likeIds());
        $this->getJson('/api/likes')->assertJsonPath('data.0.super_liked_you', true);
    }

    public function test_exclusions(): void
    {
        $visible = $this->woman();
        $this->likes($visible);

        $this->likes($this->woman(), Swipe::PASS);                                   // a pass isn't a like
        $answered = $this->woman();
        $this->likes($answered);
        Swipe::create(['swiper_id' => $this->me->id, 'swiped_id' => $answered->id, 'type' => Swipe::PASS]); // I already swiped
        $matched = $this->woman();
        $this->likes($matched);
        MatchRecord::between($this->me->id, $matched->id);                            // already matched
        $blockedByMe = $this->woman();
        $this->likes($blockedByMe);
        Block::create(['blocker_id' => $this->me->id, 'blocked_id' => $blockedByMe->id]);
        $blockedMe = $this->woman();
        $this->likes($blockedMe);
        Block::create(['blocker_id' => $blockedMe->id, 'blocked_id' => $this->me->id]);
        $this->likes($this->woman(['account_status' => User::STATUS_SUSPENDED]));
        $this->likes($this->woman(['account_status' => User::STATUS_BANNED]));
        $this->likes($this->woman(['account_status' => User::STATUS_SHADOWBANNED]));
        $this->likes($this->woman(['paused_at' => now()]));
        $this->likes($this->woman(['email_verified_at' => null]));
        $deleted = $this->woman();
        $this->likes($deleted);
        $deleted->delete();
        $this->likes($this->woman(), Swipe::LIKE, $this->man());                      // liked someone else

        Sanctum::actingAs($this->me);
        $this->assertSame([$visible->id], $this->likeIds());
        $this->getJson('/api/likes')->assertJsonPath('meta.count', 1);
        $this->getJson('/api/conversations/unread')->assertExactJson(['unread' => 0, 'likes' => 1]);
    }

    public function test_list_is_capped_at_60_but_count_is_not(): void
    {
        $likers = User::factory()->count(62)->create(['gender' => 'female', 'interested_in' => 'male']);
        foreach ($likers as $liker) {
            $this->likes($liker);
        }

        Sanctum::actingAs($this->me);
        $this->getJson('/api/likes')
            ->assertOk()
            ->assertJsonCount(60, 'data')
            ->assertJsonPath('meta.count', 62);
        $this->getJson('/api/conversations/unread')->assertJsonPath('likes', 62);
    }

    public function test_unread_endpoint_reports_messages_and_likes(): void
    {
        $match = $this->woman();
        $conversation = MatchRecord::between($this->me->id, $match->id)->conversation;
        $conversation->messages()->create(['sender_id' => $match->id, 'body' => 'hey']);
        $this->likes($this->woman());
        $this->likes($this->woman(), Swipe::SUPER_LIKE);

        Sanctum::actingAs($this->me);
        $this->getJson('/api/conversations/unread')->assertOk()->assertExactJson(['unread' => 1, 'likes' => 2]);
    }

    public function test_liking_back_from_the_list_creates_the_match(): void
    {
        $her = $this->woman();
        $this->likes($her, Swipe::SUPER_LIKE);

        Sanctum::actingAs($this->me);
        $this->assertSame([$her->id], $this->likeIds());

        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'like'])
            ->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('match.user.id', $her->id)
            ->assertJsonPath('match.conversation_id', fn ($id) => $id !== null);

        $this->assertSame([], $this->likeIds());
        $this->getJson('/api/conversations/unread')->assertJsonPath('likes', 0);
        $this->assertCount(1, $this->published('match.created'));
        $this->assertSame([], $this->published('like.received'));
    }

    public function test_passing_from_the_list_removes_them(): void
    {
        $her = $this->woman();
        $this->likes($her);

        Sanctum::actingAs($this->me);
        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'pass'])->assertOk()->assertJsonPath('matched', false);
        $this->assertSame([], $this->likeIds());
    }

    public function test_likes_require_a_verified_email(): void
    {
        Sanctum::actingAs($this->man(['email_verified_at' => null]));
        $this->getJson('/api/likes')->assertForbidden();
    }

    public function test_a_like_tells_only_the_liked_person(): void
    {
        $her = $this->woman();

        Sanctum::actingAs($this->me);
        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'like'])->assertOk()->assertJsonPath('matched', false);

        $events = $this->published('like.received');
        $this->assertCount(1, $events);
        $this->assertSame(["private-user.{$her->id}"], $events[0]['channels']);
        $this->assertSame(['user_id' => $this->me->id, 'super' => false], $events[0]['payload']);
    }

    public function test_a_super_like_is_flagged_as_super(): void
    {
        $her = $this->woman();

        Sanctum::actingAs($this->me);
        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'super_like'])->assertOk();

        [$event] = $this->published('like.received');
        $this->assertSame(['user_id' => $this->me->id, 'super' => true], $event['payload']);
    }

    public function test_passes_and_matches_send_no_like_event(): void
    {
        $passed = $this->woman();
        $likedMe = $this->woman();
        $this->likes($likedMe);

        Sanctum::actingAs($this->me);
        $this->postJson('/api/swipes', ['user_id' => $passed->id, 'type' => 'pass'])->assertOk();
        $this->postJson('/api/swipes', ['user_id' => $likedMe->id, 'type' => 'like'])->assertOk()->assertJsonPath('matched', true);

        $this->assertSame([], $this->published('like.received'));
        $this->assertCount(1, $this->published('match.created'));
    }

    public function test_shadowbanned_likers_are_never_announced(): void
    {
        $shadow = $this->man(['account_status' => User::STATUS_SHADOWBANNED]);
        $her = $this->woman();

        Sanctum::actingAs($shadow);
        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'super_like'])->assertOk();

        $this->assertSame([], $this->published('like.received'));
        Sanctum::actingAs($her);
        $this->getJson('/api/likes')->assertJsonPath('meta.count', 0);
    }

    public function test_paused_likers_and_people_who_already_passed_on_me_get_no_event(): void
    {
        $passedOnMe = $this->woman();
        Swipe::create(['swiper_id' => $passedOnMe->id, 'swiped_id' => $this->me->id, 'type' => Swipe::PASS]);

        Sanctum::actingAs($this->me);
        $this->postJson('/api/swipes', ['user_id' => $passedOnMe->id, 'type' => 'like'])->assertOk();

        $pausedMe = $this->man(['paused_at' => now()]);
        Sanctum::actingAs($pausedMe);
        $this->postJson('/api/swipes', ['user_id' => $this->woman()->id, 'type' => 'like'])->assertOk();

        $this->assertSame([], $this->published('like.received'));
    }
}
