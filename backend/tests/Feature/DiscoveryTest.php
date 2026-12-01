<?php

namespace Tests\Feature;

use App\Models\Block;
use App\Models\Swipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private function deckIds(): array
    {
        return collect($this->getJson('/api/discover?limit=50')->assertOk()->json('data'))->pluck('id')->all();
    }

    public function test_people_outside_the_max_distance_never_appear(): void
    {
        $me = $this->man(['max_distance_km' => 50]);
        $near = $this->woman();
        $karachi = $this->woman(['latitude' => 24.861, 'longitude' => 67.010]);
        $noLocation = $this->woman(['latitude' => null, 'longitude' => null]);

        Sanctum::actingAs($me);
        $ids = $this->deckIds();

        $this->assertContains($near->id, $ids);
        $this->assertContains($noLocation->id, $ids);
        $this->assertNotContains($karachi->id, $ids);
    }

    public function test_cards_show_distance_but_never_coordinates(): void
    {
        $this->woman();
        Sanctum::actingAs($this->man());

        $card = $this->getJson('/api/discover')->assertOk()->json('data.0');
        $this->assertIsInt($card['distance_km']);
        $this->assertArrayNotHasKey('latitude', $card);
        $this->assertArrayNotHasKey('email', $card);
    }

    public function test_preferences_are_mutual(): void
    {
        $me = $this->man(['age_min' => 20, 'age_max' => 30]);
        $match = $this->woman();
        $tooOld = $this->woman(['birthdate' => now()->subYears(35)->toDateString()]);
        $wantsWomen = $this->woman(['interested_in' => 'female']);
        $wantsOlder = $this->woman(['age_min' => 30, 'age_max' => 40]);
        $aMan = $this->man();

        Sanctum::actingAs($me);
        $ids = $this->deckIds();

        $this->assertSame([$match->id], $ids);
    }

    public function test_blocked_unverified_suspended_and_deleted_people_are_hidden(): void
    {
        $me = $this->man();
        $visible = $this->woman();
        $blockedByMe = $this->woman();
        $blockedMe = $this->woman();
        $unverified = $this->woman(['email_verified_at' => null]);
        $suspended = $this->woman(['account_status' => User::STATUS_SUSPENDED]);
        $shadow = $this->woman(['account_status' => User::STATUS_SHADOWBANNED]);
        $deleted = $this->woman();
        $deleted->delete();

        Block::create(['blocker_id' => $me->id, 'blocked_id' => $blockedByMe->id]);
        Block::create(['blocker_id' => $blockedMe->id, 'blocked_id' => $me->id]);

        Sanctum::actingAs($me);
        $this->assertSame([$visible->id], $this->deckIds());
    }

    public function test_super_likers_come_first(): void
    {
        $me = $this->man();
        $this->woman(['bio' => 'complete', 'last_active_at' => now()]);
        $superLiker = $this->woman(['latitude' => 31.9, 'longitude' => 74.6, 'last_active_at' => now()->subDays(10)]);
        Swipe::create(['swiper_id' => $superLiker->id, 'swiped_id' => $me->id, 'type' => 'super_like']);

        Sanctum::actingAs($me);
        $this->getJson('/api/discover')
            ->assertOk()
            ->assertJsonPath('data.0.id', $superLiker->id)
            ->assertJsonPath('data.0.super_liked_you', true);
    }

    public function test_cursor_pagination_never_repeats_a_card(): void
    {
        $me = $this->man();
        $women = User::factory()->count(25)->create([
            'gender' => 'female', 'interested_in' => 'male',
            'birthdate' => now()->subYears(25)->toDateString(),
            'latitude' => 31.52, 'longitude' => 74.36,
        ]);

        Sanctum::actingAs($me);
        $seen = [];
        $cursor = null;
        $pages = 0;

        do {
            $res = $this->getJson('/api/discover?limit=10'.($cursor ? "&cursor={$cursor}" : ''))->assertOk();
            $seen = array_merge($seen, collect($res->json('data'))->pluck('id')->all());
            $cursor = $res->json('next_cursor');
            $pages++;
        } while ($cursor && $pages < 10);

        $this->assertSame(3, $pages);
        $this->assertCount(25, $seen);
        $this->assertSame(count($seen), count(array_unique($seen)));
        $this->assertEqualsCanonicalizing($women->pluck('id')->all(), $seen);
    }

    public function test_profile_detail_is_hidden_when_blocked(): void
    {
        $me = $this->man();
        $her = $this->woman();
        Sanctum::actingAs($me);

        $this->getJson("/api/users/{$her->id}")->assertOk()->assertJsonPath('data.id', $her->id);

        Block::create(['blocker_id' => $her->id, 'blocked_id' => $me->id]);
        $this->getJson("/api/users/{$her->id}")->assertNotFound();
    }
}
