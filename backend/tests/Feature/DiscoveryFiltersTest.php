<?php

namespace Tests\Feature;

use App\Models\Swipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DiscoveryFiltersTest extends TestCase
{
    use RefreshDatabase;

    private function deckIds(): array
    {
        return collect($this->getJson('/api/discover?limit=50')->assertOk()->json('data'))->pluck('id')->all();
    }

    private function filter(User $me, array $filters): void
    {
        Sanctum::actingAs($me);
        $this->putJson('/api/profile', ['filters' => $filters])->assertOk();
    }

    public function test_no_filters_by_default(): void
    {
        Sanctum::actingAs($this->man());

        $this->getJson('/api/profile')->assertOk()->assertJsonPath('data.preferences.filters', [
            'goals' => [],
            'height_min' => null,
            'height_max' => null,
            'interests' => [],
            'active_recently' => false,
            'has_bio' => false,
            'min_photos' => 0,
        ]);
    }

    public function test_goal_filter_keeps_only_the_chosen_goals(): void
    {
        $me = $this->man();
        $longTerm = $this->woman(['relationship_goal' => 'long_term']);
        $friends = $this->woman(['relationship_goal' => 'friends']);
        $shortTerm = $this->woman(['relationship_goal' => 'short_term']);
        $unset = $this->woman(['relationship_goal' => null]);

        $this->filter($me, ['goals' => ['long_term', 'friends']]);

        $this->assertEqualsCanonicalizing([$longTerm->id, $friends->id], $this->deckIds());
    }

    public function test_height_filter_is_a_range_and_a_reversed_range_is_swapped(): void
    {
        $me = $this->man();
        $short = $this->woman(['height_cm' => 155]);
        $middle = $this->woman(['height_cm' => 170]);
        $tall = $this->woman(['height_cm' => 185]);
        $unset = $this->woman(['height_cm' => null]);

        $this->filter($me, ['height_min' => 180, 'height_max' => 160]);
        $this->getJson('/api/profile')
            ->assertJsonPath('data.preferences.filters.height_min', 160)
            ->assertJsonPath('data.preferences.filters.height_max', 180);
        $this->assertSame([$middle->id], $this->deckIds());

        $this->filter($me, ['height_max' => null]);
        $this->assertEqualsCanonicalizing([$middle->id, $tall->id], $this->deckIds());
    }

    public function test_interest_filter_matches_any_chosen_interest(): void
    {
        $me = $this->man();
        $hiker = $this->woman(['interests' => ['Hiking', 'Books']]);
        $cook = $this->woman(['interests' => ['Cooking']]);
        $gamer = $this->woman(['interests' => ['Gaming']]);
        $none = $this->woman(['interests' => []]);

        $this->filter($me, ['interests' => ['Hiking', 'Cooking']]);

        $this->assertEqualsCanonicalizing([$hiker->id, $cook->id], $this->deckIds());
    }

    public function test_activity_bio_and_photo_filters(): void
    {
        $me = $this->man();
        $ideal = $this->woman(['last_active_at' => now()->subHour(), 'bio' => 'Hello there']);
        $ideal->photos()->create(['url' => 'https://example.com/1.jpg', 'position' => 1, 'status' => 'approved']);
        $ideal->photos()->create(['url' => 'https://example.com/2.jpg', 'position' => 2, 'status' => 'approved']);

        $stale = $this->woman(['last_active_at' => now()->subDays(20), 'bio' => 'Hello']);
        $noBio = $this->woman(['last_active_at' => now(), 'bio' => null]);
        $onePhoto = $this->woman(['last_active_at' => now(), 'bio' => 'Hello']);
        $onePhoto->photos()->create(['url' => 'https://example.com/3.jpg', 'position' => 1, 'status' => 'approved']);
        // A photo still waiting for review doesn't count.
        $onePhoto->photos()->create(['url' => 'https://example.com/4.jpg', 'position' => 2, 'status' => 'pending']);

        $this->filter($me, ['active_recently' => true]);
        $this->assertNotContains($stale->id, $this->deckIds());
        $this->assertContains($noBio->id, $this->deckIds());

        $this->filter($me, ['has_bio' => true]);
        $this->assertNotContains($noBio->id, $this->deckIds());

        $this->filter($me, ['min_photos' => 2]);
        $this->assertSame([$ideal->id], $this->deckIds());
    }

    public function test_filters_merge_and_clearing_brings_everyone_back(): void
    {
        $me = $this->man();
        $a = $this->woman(['relationship_goal' => 'friends', 'height_cm' => 160]);
        $b = $this->woman(['relationship_goal' => 'long_term', 'height_cm' => 180]);

        $this->filter($me, ['goals' => ['friends']]);
        $this->filter($me, ['height_min' => 150]); // goals stay as they were
        $this->assertSame([$a->id], $this->deckIds());

        $this->filter($me, ['goals' => [], 'height_min' => null]);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $this->deckIds());
    }

    public function test_bad_filter_values_are_rejected(): void
    {
        Sanctum::actingAs($this->man());

        $this->putJson('/api/profile', ['filters' => ['goals' => ['marriage']]])->assertJsonValidationErrors('filters.goals.0');
        $this->putJson('/api/profile', ['filters' => ['height_min' => 20]])->assertJsonValidationErrors('filters.height_min');
        $this->putJson('/api/profile', ['filters' => ['min_photos' => 9]])->assertJsonValidationErrors('filters.min_photos');
        $this->putJson('/api/profile', ['filters' => ['interests' => ['a', 'b', 'c', 'd', 'e', 'f']]])->assertJsonValidationErrors('filters.interests');
    }

    public function test_filters_never_hide_someone_from_the_likes_list(): void
    {
        $me = $this->man();
        $liker = $this->woman(['relationship_goal' => 'short_term']);
        Swipe::create(['swiper_id' => $liker->id, 'swiped_id' => $me->id, 'type' => 'like']);

        $this->filter($me, ['goals' => ['long_term']]);

        $this->assertSame([], $this->deckIds());
        $this->getJson('/api/likes')->assertOk()->assertJsonPath('data.0.id', $liker->id);
    }

    public function test_other_people_cannot_see_my_filters(): void
    {
        $me = $this->man();
        $her = $this->woman();
        $this->filter($me, ['goals' => ['friends']]);

        Sanctum::actingAs($her);
        $profile = $this->getJson("/api/users/{$me->id}")->assertOk()->json('data');

        $this->assertArrayNotHasKey('preferences', $profile);
        $this->assertArrayNotHasKey('privacy', $profile);
    }
}
