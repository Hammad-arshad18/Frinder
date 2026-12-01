<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\SecurityAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    /** Log in over HTTP so the requests carry a real token. */
    private function login(User $user, string $device, string $password = 'password'): string
    {
        return $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => $password,
            'device_name' => $device,
        ])->assertOk()->json('token');
    }

    private function as(string $token): static
    {
        // Drop the guard's cached user so each request is authenticated by its own token.
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    public function test_changing_the_password_needs_the_current_one(): void
    {
        Notification::fake();
        $user = $this->man();
        $token = $this->login($user, 'Pixel 9');

        $this->as($token)->putJson('/api/auth/password', [
            'current_password' => 'wrong-password1',
            'password' => 'brand-new-pass1',
            'password_confirmation' => 'brand-new-pass1',
        ])->assertJsonValidationErrors('current_password');

        $this->as($token)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'short1',
            'password_confirmation' => 'short1',
        ])->assertJsonValidationErrors('password');

        $this->as($token)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertJsonValidationErrors('password');

        Notification::assertNotSentTo($user, SecurityAlert::class, fn ($n) => $n->event === SecurityAlert::PASSWORD_CHANGED);
    }

    public function test_changing_the_password_signs_out_other_devices_and_emails_the_owner(): void
    {
        Notification::fake();
        $user = $this->man();
        $phone = $this->login($user, 'Pixel 9');
        $tablet = $this->login($user, 'Galaxy Tab');

        $this->as($phone)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'brand-new-pass1',
            'password_confirmation' => 'brand-new-pass1',
        ])->assertOk()->assertJsonPath('signed_out', 1);

        $this->as($phone)->getJson('/api/auth/me')->assertOk()
            ->assertJsonPath('user.password_changed_at', fn ($at) => $at !== null);
        $this->as($tablet)->getJson('/api/auth/me')->assertUnauthorized();

        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->event === SecurityAlert::PASSWORD_CHANGED);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->assertUnprocessable();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'brand-new-pass1'])->assertOk();
    }

    public function test_sessions_list_this_device_first_and_can_be_revoked(): void
    {
        Notification::fake();
        $user = $this->man();
        $phone = $this->login($user, 'Pixel 9');
        $tablet = $this->login($user, 'Galaxy Tab');
        $laptop = $this->login($user, 'iPhone 17');

        $sessions = $this->as($phone)->getJson('/api/auth/sessions')->assertOk()->json('data');
        $this->assertCount(3, $sessions);
        $this->assertSame('Pixel 9', $sessions[0]['device']);
        $this->assertTrue($sessions[0]['current']);
        $this->assertEqualsCanonicalizing(['Pixel 9', 'Galaxy Tab', 'iPhone 17'], array_column($sessions, 'device'));

        $tabletId = collect($sessions)->firstWhere('device', 'Galaxy Tab')['id'];
        $this->as($phone)->deleteJson("/api/auth/sessions/{$tabletId}")->assertNoContent();
        $this->as($tablet)->getJson('/api/auth/me')->assertUnauthorized();
        $this->as($laptop)->getJson('/api/auth/me')->assertOk();

        $this->as($phone)->postJson('/api/auth/sessions/revoke-others')->assertOk()->assertJsonPath('signed_out', 1);
        $this->as($laptop)->getJson('/api/auth/me')->assertUnauthorized();
        $this->as($phone)->getJson('/api/auth/me')->assertOk();
    }

    public function test_nobody_can_revoke_someone_elses_session(): void
    {
        Notification::fake();
        $mine = $this->login($this->man(), 'Pixel 9');
        $other = $this->woman();
        $theirs = $this->login($other, 'iPhone 17');
        $theirId = $other->tokens()->first()->id;

        $this->as($mine)->deleteJson("/api/auth/sessions/{$theirId}")->assertNotFound();
        $this->as($theirs)->getJson('/api/auth/me')->assertOk();
    }

    public function test_a_sign_in_on_a_new_device_emails_the_owner_once(): void
    {
        Notification::fake();
        $user = $this->man();

        // The very first login is not "new device" news.
        $this->login($user, 'Pixel 9');
        Notification::assertNothingSent();

        $this->login($user, 'Pixel 9');
        Notification::assertNothingSent();

        $this->login($user, 'Unknown laptop');
        Notification::assertSentToTimes($user, SecurityAlert::class, 1);
        Notification::assertSentTo($user, SecurityAlert::class, fn ($n) => $n->event === SecurityAlert::NEW_LOGIN && $n->device === 'Unknown laptop');
    }

    public function test_guessing_the_password_with_a_stolen_token_is_rate_limited(): void
    {
        Notification::fake();
        $token = $this->login($this->man(), 'Pixel 9');

        foreach (range(1, 5) as $i) {
            $this->as($token)->putJson('/api/auth/password', [
                'current_password' => "guess-number-{$i}",
                'password' => 'brand-new-pass1',
                'password_confirmation' => 'brand-new-pass1',
            ])->assertUnprocessable();
        }

        $this->as($token)->putJson('/api/auth/password', [
            'current_password' => 'password',
            'password' => 'brand-new-pass1',
            'password_confirmation' => 'brand-new-pass1',
        ])->assertTooManyRequests();
    }
}
