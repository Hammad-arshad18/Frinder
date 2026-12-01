<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_updates_preferences_interests_and_prompts(): void
    {
        $me = $this->man();
        Sanctum::actingAs($me);

        $this->putJson('/api/profile', [
            'bio' => 'Hello',
            'job_title' => 'Chef',
            'age_min' => 35,
            'age_max' => 25, // swapped automatically
            'max_distance_km' => 30,
            'interests' => ['Coffee', 'Hiking'],
            'prompts' => [['question' => 'My ideal Sunday', 'answer' => 'Sleeping in']],
            'notifications' => ['messages' => false, 'quiet_hours_start' => 22, 'quiet_hours_end' => 7],
        ])
            ->assertOk()
            ->assertJsonPath('data.preferences.age_min', 25)
            ->assertJsonPath('data.preferences.age_max', 35)
            ->assertJsonPath('data.preferences.max_distance_km', 30)
            ->assertJsonPath('data.preferences.notifications.messages', false)
            ->assertJsonPath('data.preferences.notifications.matches', true)
            ->assertJsonPath('data.interests', ['Coffee', 'Hiking'])
            ->assertJsonPath('data.prompts.0.answer', 'Sleeping in');
    }

    public function test_too_many_prompts_are_rejected(): void
    {
        Sanctum::actingAs($this->man());

        $prompt = ['question' => 'Q', 'answer' => 'A'];
        $this->putJson('/api/profile', ['prompts' => [$prompt, $prompt, $prompt, $prompt]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prompts');
    }

    public function test_location_is_rounded_and_never_exposed_to_others(): void
    {
        $me = $this->man(['latitude' => null, 'longitude' => null]);
        $her = $this->woman();
        Sanctum::actingAs($me);

        $this->postJson('/api/profile/location', ['latitude' => 31.5204567, 'longitude' => 74.3587123])
            ->assertOk()
            ->assertJsonPath('data.has_location', true);

        $this->assertSame(31.52, $me->fresh()->latitude);
        $this->assertSame(74.359, $me->fresh()->longitude);

        $json = $this->getJson("/api/users/{$her->id}")->assertOk()->json('data');
        $this->assertArrayNotHasKey('latitude', $json);
        $this->assertArrayNotHasKey('longitude', $json);
        $this->assertArrayNotHasKey('email', $json);
        $this->assertSame(2, $json['distance_km']);
    }
}
