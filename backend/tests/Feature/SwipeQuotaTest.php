<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\MatchRecord;
use App\Models\Swipe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SwipeQuotaTest extends TestCase
{
    use RefreshDatabase;

    public function test_one_free_super_like_per_day(): void
    {
        $me = $this->man();
        [$a, $b] = [$this->woman(), $this->woman()];
        Sanctum::actingAs($me);

        $this->postJson('/api/swipes', ['user_id' => $a->id, 'type' => 'super_like'])
            ->assertOk()
            ->assertJsonPath('quota.super_likes_remaining', 0);

        $this->postJson('/api/swipes', ['user_id' => $b->id, 'type' => 'super_like'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');

        $this->travelTo(now()->utc()->addDay()->startOfDay()->addMinute());
        $this->postJson('/api/swipes', ['user_id' => $b->id, 'type' => 'super_like'])->assertOk();
    }

    public function test_a_super_like_back_creates_a_match_and_conversation(): void
    {
        $me = $this->man();
        $her = $this->woman();
        Swipe::create(['swiper_id' => $her->id, 'swiped_id' => $me->id, 'type' => 'super_like']);
        Sanctum::actingAs($me);

        $res = $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'like'])
            ->assertOk()
            ->assertJsonPath('matched', true);

        $this->assertNotNull($res->json('match.conversation_id'));
    }

    public function test_rewind_restores_the_last_card_once_per_day(): void
    {
        $me = $this->man();
        $her = $this->woman();
        Sanctum::actingAs($me);

        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'pass'])->assertOk();
        $this->assertNotContains($her->id, collect($this->getJson('/api/discover')->json('data'))->pluck('id'));

        $this->postJson('/api/swipes/rewind')
            ->assertOk()
            ->assertJsonPath('user.id', $her->id)
            ->assertJsonPath('type', 'pass')
            ->assertJsonPath('quota.rewinds_remaining', 0);

        $this->assertDatabaseMissing('swipes', ['swiper_id' => $me->id, 'swiped_id' => $her->id]);
        $this->assertContains($her->id, collect($this->getJson('/api/discover')->json('data'))->pluck('id'));

        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'pass'])->assertOk();
        $this->postJson('/api/swipes/rewind')->assertUnprocessable();
    }

    public function test_matched_likes_and_old_swipes_cannot_be_rewound(): void
    {
        $me = $this->man();
        $her = $this->woman();
        Swipe::create(['swiper_id' => $her->id, 'swiped_id' => $me->id, 'type' => 'like']);
        Sanctum::actingAs($me);

        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'like'])->assertJsonPath('matched', true);
        $this->postJson('/api/swipes/rewind')->assertUnprocessable();
        $this->assertSame(1, MatchRecord::count());

        $other = $this->woman();
        $this->postJson('/api/swipes', ['user_id' => $other->id, 'type' => 'pass']);
        $this->travel(25)->hours();
        $this->postJson('/api/swipes/rewind')->assertUnprocessable();
    }

    public function test_cannot_swipe_on_blocked_people(): void
    {
        $me = $this->man();
        $her = $this->woman();
        Block::create(['blocker_id' => $her->id, 'blocked_id' => $me->id]);
        Sanctum::actingAs($me);

        $this->postJson('/api/swipes', ['user_id' => $her->id, 'type' => 'like'])->assertUnprocessable();
    }
}
