<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordCode;
use App\Notifications\VerifyEmailCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ayesha',
            'email' => 'Ayesha@Example.com',
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'birthdate' => now()->subYears(25)->toDateString(),
            'gender' => 'female',
            'interested_in' => 'male',
            'accept_terms' => true,
            'confirm_age' => true,
        ], $overrides);
    }

    public function test_register_records_consents_and_sends_a_verification_code(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('must_verify_email', true)
            ->assertJsonPath('user.email', 'ayesha@example.com')
            ->assertJsonStructure(['token', 'expires_at', 'user' => ['id', 'preferences']]);

        $user = User::firstWhere('email', 'ayesha@example.com');
        $this->assertEqualsCanonicalizing(['terms', 'privacy', 'age_18'], $user->consents()->pluck('type')->all());
        Notification::assertSentTo($user, VerifyEmailCode::class);
        $this->assertNotNull($response->json('token'));
    }

    public function test_register_requires_terms_and_age_confirmation(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['accept_terms' => false, 'confirm_age' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['accept_terms', 'confirm_age']);
    }

    public function test_weak_passwords_are_rejected(): void
    {
        $this->postJson('/api/auth/register', $this->payload(['password' => 'password', 'password_confirmation' => 'password']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('password');
    }

    public function test_unverified_users_cannot_reach_discovery_until_they_enter_the_code(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        Sanctum::actingAs($user);

        $this->getJson('/api/discover')->assertForbidden()->assertJsonPath('code', 'email_unverified');

        $this->postJson('/api/auth/email/verify', ['code' => '000000'])->assertUnprocessable();

        $code = $user->issueEmailVerificationCode();
        $this->postJson('/api/auth/email/verify', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('user.email_verified', true);

        $this->getJson('/api/discover')->assertOk();
    }

    public function test_the_whole_app_waits_for_email_verification(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        Sanctum::actingAs($user);

        foreach ([
            ['GET', '/api/profile'],
            ['PUT', '/api/profile'],
            ['POST', '/api/profile/photos'],
            ['POST', '/api/devices'],
            ['GET', '/api/notifications'],
            ['GET', '/api/blocks'],
            ['POST', '/api/reports'],
            ['GET', '/api/matches'],
            ['GET', '/api/conversations'],
        ] as [$method, $uri]) {
            $this->json($method, $uri)->assertForbidden()->assertJsonPath('code', 'email_unverified');
        }

        // What the verify screen and sign-out need still works.
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.email_verified', false);
        $this->postJson('/api/auth/email/resend')->assertOk();
        Notification::assertSentTo($user, VerifyEmailCode::class);
        $this->deleteJson('/api/devices', ['token' => 'ExponentPushToken[none]'])->assertSuccessful();

        $this->postJson('/api/auth/email/verify', ['code' => $user->issueEmailVerificationCode()])->assertOk();
        $this->getJson('/api/profile')->assertOk();
    }

    public function test_expired_verification_codes_are_rejected(): void
    {
        $user = User::factory()->unverified()->create();
        $code = $user->issueEmailVerificationCode();
        $this->travel(31)->minutes();

        Sanctum::actingAs($user);
        $this->postJson('/api/auth/email/verify', ['code' => $code])->assertUnprocessable();
    }

    public function test_a_code_dies_after_too_many_wrong_tries_and_a_new_code_works(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        $code = $user->issueEmailVerificationCode();
        $wrong = $code === '000000' ? '111111' : '000000';
        Sanctum::actingAs($user);

        for ($i = 0; $i < User::EMAIL_CODE_TRIES; $i++) {
            $this->postJson('/api/auth/email/verify', ['code' => $wrong])->assertUnprocessable();
        }

        // Even the right code is refused now, and the message says what to do next.
        $this->postJson('/api/auth/email/verify', ['code' => $code])
            ->assertUnprocessable()
            ->assertJsonPath('errors.code.0', 'Too many wrong tries. Ask for the code again and use the one from the new email.');

        // The replacement is a different code with a full set of tries.
        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', true);
        $fresh = $this->sentCodes($user)->last();
        $this->assertNotSame($code, $fresh);
        $this->postJson('/api/auth/email/verify', ['code' => $fresh])->assertOk();
    }

    public function test_asking_again_sends_the_same_code_so_a_late_email_still_works(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', true);
        $this->travel(40)->seconds();
        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', true);
        $this->travel(40)->seconds();
        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', true);

        $codes = $this->sentCodes($user);
        $this->assertCount(3, $codes);
        $this->assertCount(1, $codes->unique(), 'every email must carry the same code');

        // The email that was sent first, arriving last, is as good as any.
        $this->postJson('/api/auth/email/verify', ['code' => $codes->first()])->assertOk();
    }

    public function test_tapping_resend_three_times_sends_one_email_and_no_error(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        Sanctum::actingAs($user);

        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', true);
        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', false);
        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', false);

        $this->assertCount(1, $this->sentCodes($user));

        // After the short gap a real resend goes out again.
        $this->travel(User::EMAIL_CODE_RESEND_GAP + 1)->seconds();
        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', true);
    }

    public function test_code_emails_are_capped_per_hour_with_a_wait_time(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create();
        Sanctum::actingAs($user);

        for ($i = 0; $i < User::EMAIL_CODE_SENDS_PER_HOUR; $i++) {
            $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', true);
            $this->travel(61)->seconds();
        }

        $response = $this->postJson('/api/auth/email/resend')->assertStatus(429);
        $this->assertGreaterThan(0, $response->json('retry_after'));
        $this->assertStringContainsString('ask again in', $response->json('message'));
        $this->assertCount(User::EMAIL_CODE_SENDS_PER_HOUR, $this->sentCodes($user));

        $this->travel(61)->minutes();
        $this->postJson('/api/auth/email/resend')->assertOk()->assertJsonPath('sent', true);
    }

    public function test_a_code_stored_the_old_hashed_way_still_verifies(): void
    {
        $user = User::factory()->unverified()->create();
        $user->forceFill([
            'email_verification_code' => Hash::make('424242'),
            'email_verification_expires_at' => now()->addMinutes(10),
        ])->save();

        Sanctum::actingAs($user);
        $this->postJson('/api/auth/email/verify', ['code' => '424242'])->assertOk();
    }

    /** The codes of every verification email sent to this user, oldest first. */
    private function sentCodes(User $user): Collection
    {
        return Notification::sent($user, VerifyEmailCode::class)->map(fn (VerifyEmailCode $n) => $n->code)->values();
    }

    public function test_plain_throttles_say_how_long_to_wait(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        for ($i = 0; $i < 5; $i++) {
            $this->putJson('/api/auth/password', [])->assertUnprocessable();
        }

        $response = $this->putJson('/api/auth/password', [])->assertStatus(429);
        $this->assertGreaterThan(0, $response->json('retry_after'));
        $this->assertStringContainsString('Try again in', $response->json('message'));
    }

    public function test_asking_for_a_reset_email_does_not_use_up_the_tries_for_setting_the_password(): void
    {
        Notification::fake();
        User::factory()->create(['email' => 'x@example.com']);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/auth/password/forgot', ['email' => 'x@example.com'])->assertOk();
        }
        $this->postJson('/api/auth/password/forgot', ['email' => 'x@example.com'])
            ->assertStatus(429)
            ->assertJsonStructure(['message', 'retry_after']);

        $this->postJson('/api/auth/password/reset', [
            'email' => 'x@example.com', 'token' => 'not-the-token', 'password' => 'newsecret123', 'password_confirmation' => 'newsecret123',
        ])->assertUnprocessable();
    }

    public function test_register_still_signs_in_when_the_code_email_fails_to_send(): void
    {
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('SMTP down'));

        $this->postJson('/api/auth/register', $this->payload())
            ->assertCreated()
            ->assertJsonPath('must_verify_email', true);

        $this->assertDatabaseHas('users', ['email' => 'ayesha@example.com']);
    }

    public function test_login_returns_a_session_and_bans_are_enforced(): void
    {
        $user = User::factory()->create(['email' => 'x@example.com']);

        $this->postJson('/api/auth/login', ['email' => 'X@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('must_verify_email', false);

        $user->forceFill(['account_status' => User::STATUS_BANNED])->save();

        $this->postJson('/api/auth/login', ['email' => 'x@example.com', 'password' => 'password'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_tokens_expire(): void
    {
        $user = User::factory()->create();
        $token = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])->json('token');

        $this->withToken($token)->getJson('/api/auth/me')->assertOk();

        $this->travel(31)->days();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/auth/me')->assertUnauthorized();
    }

    public function test_password_reset_is_generic_and_signs_out_every_device(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $user->createToken('old-phone');

        $this->postJson('/api/auth/password/forgot', ['email' => 'nobody@example.com'])->assertOk();
        $this->postJson('/api/auth/password/forgot', ['email' => $user->email])->assertOk();

        $token = null;
        Notification::assertSentTo($user, ResetPasswordCode::class, function ($n) use (&$token) {
            $token = $n->token;

            return true;
        });

        $this->postJson('/api/auth/password/reset', [
            'email' => $user->email,
            'token' => $token,
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])->assertOk();

        $this->assertSame(0, $user->tokens()->count());
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'newpass123'])->assertOk();
    }

    public function test_api_errors_are_json(): void
    {
        $this->getJson('/api/does-not-exist')->assertNotFound()->assertJsonStructure(['message']);
        $this->get('/api/profile', ['Accept' => 'text/html'])->assertUnauthorized()->assertJsonStructure(['message']);
    }
}
