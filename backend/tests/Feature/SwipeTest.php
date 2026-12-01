<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\Swipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SwipeTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_mutual_like_creates_a_match(): void
    {
        $me = User::factory()->create(['gender' => 'male', 'interested_in' => 'female']);
        $them = User::factory()->create(['gender' => 'female', 'interested_in' => 'male']);

        // They liked us first.
        Swipe::create(['swiper_id' => $them->id, 'swiped_id' => $me->id, 'type' => 'like']);

        Sanctum::actingAs($me);

        $this->postJson('/api/swipes', ['user_id' => $them->id, 'type' => 'like'])
            ->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('match.user.id', $them->id);

        $this->assertDatabaseHas('matches', [
            'user_one_id' => min($me->id, $them->id),
            'user_two_id' => max($me->id, $them->id),
        ]);
    }

    public function test_a_pass_never_matches(): void
    {
        $me = User::factory()->create();
        $them = User::factory()->create();

        Swipe::create(['swiper_id' => $them->id, 'swiped_id' => $me->id, 'type' => 'like']);

        Sanctum::actingAs($me);

        $this->postJson('/api/swipes', ['user_id' => $them->id, 'type' => 'pass'])
            ->assertOk()
            ->assertJsonPath('matched', false);

        $this->assertSame(0, MatchRecord::count());
    }

    public function test_swiping_yourself_is_rejected(): void
    {
        $me = User::factory()->create();
        Sanctum::actingAs($me);

        $this->postJson('/api/swipes', ['user_id' => $me->id, 'type' => 'like'])
            ->assertStatus(422);
    }

    public function test_discovery_hides_people_already_swiped(): void
    {
        $me = User::factory()->create(['gender' => 'male', 'interested_in' => 'female']);
        $them = User::factory()->create([
            'gender' => 'female',
            'interested_in' => 'male',
            'birthdate' => now()->subYears(24)->toDateString(),
        ]);

        Sanctum::actingAs($me);
        $this->postJson('/api/swipes', ['user_id' => $them->id, 'type' => 'pass'])->assertOk();

        $ids = collect($this->getJson('/api/discover')->assertOk()->json('data'))->pluck('id');

        $this->assertNotContains($them->id, $ids);
    }

    public function test_underage_users_cannot_register(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Too Young',
            'email' => 'young@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'birthdate' => now()->subYears(17)->toDateString(),
            'gender' => 'female',
            'interested_in' => 'everyone',
        ])->assertStatus(422)->assertJsonValidationErrors('birthdate');
    }
}
