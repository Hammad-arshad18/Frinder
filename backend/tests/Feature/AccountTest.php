<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\ModerationAction;
use App\Models\Swipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_deleting_an_account_needs_the_password_and_hides_the_user_everywhere(): void
    {
        $me = $this->man();
        $her = $this->woman();
        MatchRecord::between($me->id, $her->id);
        $me->createToken('phone');

        Sanctum::actingAs($me);
        $this->deleteJson('/api/account', ['password' => 'wrong'])->assertUnprocessable();
        $this->deleteJson('/api/account', ['password' => 'password'])->assertNoContent();

        $this->assertSoftDeleted($me);
        $this->assertSame(0, $me->tokens()->count());
        $this->assertSame(0, MatchRecord::count());

        Sanctum::actingAs($her->fresh());
        $ids = collect($this->getJson('/api/discover')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($me->id, $ids);
        $this->getJson('/api/matches')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_deleted_accounts_are_purged_after_the_grace_window(): void
    {
        $me = $this->man();
        $me->delete();

        $this->artisan('frinder:purge-deleted')->assertSuccessful();
        $this->assertNotNull(User::withTrashed()->find($me->id));

        $this->travel(31)->days();
        $this->artisan('frinder:purge-deleted')->assertSuccessful();

        $this->assertNull(User::withTrashed()->find($me->id));
        $this->assertTrue(ModerationAction::where('target_user_id', $me->id)->where('action', 'account:purged')->exists());
    }

    public function test_export_contains_everything_tied_to_the_user(): void
    {
        $me = $this->man();
        $her = $this->woman();
        Swipe::create(['swiper_id' => $me->id, 'swiped_id' => $her->id, 'type' => 'like']);

        Sanctum::actingAs($me);
        $this->getJson('/api/account/export')
            ->assertOk()
            ->assertJsonPath('account.email', $me->email)
            ->assertJsonPath('swipes.0.user_id', $her->id)
            ->assertJsonStructure(['account', 'photos', 'swipes', 'matches', 'messages_sent', 'blocks', 'consents', 'devices']);
    }

    public function test_suspended_users_are_stopped_but_can_still_export_and_delete(): void
    {
        $me = $this->man(['account_status' => User::STATUS_SUSPENDED]);
        Sanctum::actingAs($me);

        $this->getJson('/api/profile')->assertForbidden()->assertJsonPath('code', 'account_suspended');
        $this->getJson('/api/auth/me')->assertOk()->assertJsonPath('user.account_status', 'suspended');
        $this->getJson('/api/account/export')->assertOk();
        $this->deleteJson('/api/account', ['password' => 'password'])->assertNoContent();
    }

    public function test_shadowbanned_users_are_not_told(): void
    {
        $me = $this->man(['account_status' => User::STATUS_SHADOWBANNED]);
        Sanctum::actingAs($me);

        $this->getJson('/api/profile')->assertOk()->assertJsonPath('data.account_status', 'active');
    }
}
