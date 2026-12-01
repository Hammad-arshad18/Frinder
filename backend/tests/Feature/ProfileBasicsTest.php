<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\Swipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileBasicsTest extends TestCase
{
    use RefreshDatabase;

    public function test_relationship_goal_and_height_can_be_set_and_cleared(): void
    {
        $me = $this->man(['relationship_goal' => null, 'height_cm' => null]);
        Sanctum::actingAs($me);

        $this->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.relationship_goal', null)
            ->assertJsonPath('data.height_cm', null);

        $this->putJson('/api/profile', ['relationship_goal' => 'long_term_open', 'height_cm' => 178])
            ->assertOk()
            ->assertJsonPath('data.relationship_goal', 'long_term_open')
            ->assertJsonPath('data.height_cm', 178);

        $this->putJson('/api/profile', ['relationship_goal' => null, 'height_cm' => null])
            ->assertOk()
            ->assertJsonPath('data.relationship_goal', null)
            ->assertJsonPath('data.height_cm', null);
    }

    public function test_invalid_goal_and_height_are_rejected(): void
    {
        Sanctum::actingAs($this->man());

        $this->putJson('/api/profile', ['relationship_goal' => 'marriage'])
            ->assertUnprocessable()->assertJsonValidationErrors('relationship_goal');

        foreach ([119, 231, 'tall', 170.5] as $height) {
            $this->putJson('/api/profile', ['height_cm' => $height])
                ->assertUnprocessable()->assertJsonValidationErrors('height_cm');
        }

        foreach ([120, 230] as $height) {
            $this->putJson('/api/profile', ['height_cm' => $height])->assertOk()->assertJsonPath('data.height_cm', $height);
        }
    }

    public function test_goal_and_height_are_public_and_always_present(): void
    {
        $me = $this->man();
        $set = $this->woman(['relationship_goal' => 'friends', 'height_cm' => 165]);
        $unset = $this->woman(['relationship_goal' => null, 'height_cm' => null]);
        Sanctum::actingAs($me);

        $this->getJson("/api/users/{$set->id}")
            ->assertOk()
            ->assertJsonPath('data.relationship_goal', 'friends')
            ->assertJsonPath('data.height_cm', 165)
            ->assertJsonMissingPath('data.paused');

        $json = $this->getJson("/api/users/{$unset->id}")->assertOk()->json('data');
        $this->assertArrayHasKey('relationship_goal', $json);
        $this->assertArrayHasKey('height_cm', $json);
        $this->assertNull($json['relationship_goal']);
        $this->assertNull($json['height_cm']);
    }

    public function test_completeness_counts_goal_and_height_and_can_reach_100(): void
    {
        $me = $this->man([
            'bio' => 'Hi', 'city' => 'Lahore', 'job_title' => 'Chef',
            'interests' => ['A', 'B', 'C'], 'prompts' => [['question' => 'Q', 'answer' => 'A']],
            'relationship_goal' => null, 'height_cm' => null,
        ]);
        foreach (range(1, 3) as $i) {
            $me->photos()->create(['url' => "https://example.com/{$i}.jpg", 'position' => $i, 'status' => 'approved']);
        }
        Sanctum::actingAs($me);

        $partial = $this->getJson('/api/profile')->json('data.profile_completeness');
        $this->assertLessThan(100, $partial);

        $this->putJson('/api/profile', ['relationship_goal' => 'long_term', 'height_cm' => 180])
            ->assertOk()
            ->assertJsonPath('data.profile_completeness', 100);
    }

    public function test_factory_fills_valid_goal_and_height(): void
    {
        $user = User::factory()->create();

        $this->assertContains($user->relationship_goal, User::RELATIONSHIP_GOALS);
        $this->assertGreaterThanOrEqual(120, $user->height_cm);
        $this->assertLessThanOrEqual(230, $user->height_cm);
    }

    public function test_pausing_and_unpausing(): void
    {
        $me = $this->man();
        Sanctum::actingAs($me);

        $this->getJson('/api/profile')->assertJsonPath('data.paused', false);

        $this->putJson('/api/profile', ['paused' => true])->assertOk()->assertJsonPath('data.paused', true);
        $pausedAt = $me->fresh()->paused_at;
        $this->assertNotNull($pausedAt);

        // Pausing again keeps the original timestamp.
        $this->travel(5)->minutes();
        $this->putJson('/api/profile', ['paused' => true])->assertOk()->assertJsonPath('data.paused', true);
        $this->assertTrue($pausedAt->equalTo($me->fresh()->paused_at));

        // Other edits leave the pause alone.
        $this->putJson('/api/profile', ['bio' => 'Still here'])->assertOk()->assertJsonPath('data.paused', true);

        $this->putJson('/api/profile', ['paused' => false])->assertOk()->assertJsonPath('data.paused', false);
        $this->assertNull($me->fresh()->paused_at);

        $this->putJson('/api/profile', ['paused' => 'sometimes'])
            ->assertUnprocessable()->assertJsonValidationErrors('paused');
    }

    public function test_paused_people_leave_other_decks_but_keep_their_own_deck_and_chats(): void
    {
        Notification::fake();
        $me = $this->man();
        $paused = $this->woman(['paused_at' => now()]);
        $active = $this->woman();
        $conversation = MatchRecord::between($me->id, $paused->id)->conversation;

        Sanctum::actingAs($me);
        $ids = collect($this->getJson('/api/discover')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$active->id], $ids);

        // A super like from a paused person doesn't smuggle them back in either.
        $pausedSuperLiker = $this->woman(['paused_at' => now()]);
        Swipe::create(['swiper_id' => $pausedSuperLiker->id, 'swiped_id' => $me->id, 'type' => 'super_like']);
        $ids = collect($this->getJson('/api/discover')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$active->id], $ids);

        // The paused person still sees their own deck and can chat.
        $other = $this->man();
        Sanctum::actingAs($paused);
        $ids = collect($this->getJson('/api/discover')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertContains($other->id, $ids);

        $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => 'Hi'])->assertCreated();
        $this->getJson('/api/conversations')->assertOk()->assertJsonPath('data.0.id', $conversation->id);

        Sanctum::actingAs($me);
        $this->getJson('/api/conversations')->assertOk()->assertJsonPath('data.0.user.id', $paused->id);
    }
}
