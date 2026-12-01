<?php

namespace Tests\Feature;

use App\Models\MatchRecord;
use App\Models\ModerationAction;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporting_hides_the_profile_from_the_reporter_instantly(): void
    {
        $me = $this->man();
        $her = $this->woman();
        Sanctum::actingAs($me);

        $this->postJson('/api/reports', ['user_id' => $her->id, 'reason' => 'spam'])->assertCreated();

        $ids = collect($this->getJson('/api/discover')->json('data'))->pluck('id');
        $this->assertNotContains($her->id, $ids);
        $this->assertDatabaseHas('blocks', ['blocker_id' => $me->id, 'blocked_id' => $her->id]);
    }

    public function test_other_needs_details(): void
    {
        Sanctum::actingAs($this->man());
        $this->postJson('/api/reports', ['user_id' => $this->woman()->id, 'reason' => 'other'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('details');
    }

    public function test_an_underage_report_suspends_within_one_request(): void
    {
        $her = $this->woman();
        $her->createToken('phone');
        Sanctum::actingAs($this->man());

        $this->postJson('/api/reports', ['user_id' => $her->id, 'reason' => 'underage'])->assertCreated();

        $this->assertSame(User::STATUS_SUSPENDED, $her->fresh()->account_status);
        $this->assertSame(0, $her->tokens()->count());
        $this->assertTrue(ModerationAction::where('target_user_id', $her->id)->where('action', 'status:suspended')->whereNull('actor_id')->exists());
    }

    public function test_three_distinct_reporters_shadowban_until_review(): void
    {
        $target = $this->woman();

        foreach (range(1, 3) as $i) {
            Sanctum::actingAs($this->man());
            $this->postJson('/api/reports', ['user_id' => $target->id, 'reason' => 'fake_profile'])->assertCreated();
            $this->assertSame($i < 3 ? 'active' : 'shadowbanned', $target->fresh()->account_status);
        }

        // A bystander no longer sees her.
        Sanctum::actingAs($this->man());
        $this->assertNotContains($target->id, collect($this->getJson('/api/discover')->json('data'))->pluck('id'));

        // A moderator dismisses → visible again, decision audited.
        $admin = User::factory()->create(['is_admin' => true]);
        $admin->forceFill(['is_admin' => true])->save();
        Sanctum::actingAs($admin);

        $report = Report::first();
        $this->getJson('/api/admin/reports')->assertOk()->assertJsonCount(3, 'data');
        $this->postJson("/api/admin/reports/{$report->id}/resolve", ['action' => 'dismiss', 'note' => 'looks legit'])
            ->assertOk()
            ->assertJsonPath('data.status', 'dismissed');

        $this->assertSame('active', $target->fresh()->account_status);
        $this->assertSame(0, Report::where('status', 'open')->count());
        $this->assertTrue(ModerationAction::where('actor_id', $admin->id)->where('action', 'report:dismiss')->exists());
    }

    public function test_message_reports_keep_evidence_after_the_chat_is_gone(): void
    {
        $me = $this->man();
        $her = $this->woman();
        $conversation = MatchRecord::between($me->id, $her->id)->conversation;
        $message = $conversation->messages()->create(['sender_id' => $her->id, 'body' => 'send me money']);

        Sanctum::actingAs($me);
        $this->postJson('/api/reports', ['user_id' => $her->id, 'reason' => 'scam', 'message_id' => $message->id])->assertCreated();

        $this->assertDatabaseCount('matches', 0);
        $this->assertSame('send me money', Report::first()->evidence['message']['body']);
    }

    public function test_block_unblock_and_list(): void
    {
        $me = $this->man();
        $her = $this->woman();
        MatchRecord::between($me->id, $her->id);
        Sanctum::actingAs($me);

        $this->postJson('/api/blocks', ['user_id' => $her->id])->assertCreated();
        $this->assertDatabaseCount('matches', 0);
        $this->getJson('/api/blocks')->assertJsonPath('data.0.user_id', $her->id);

        $this->deleteJson("/api/blocks/{$her->id}")->assertNoContent();
        $this->getJson('/api/blocks')->assertJsonCount(0, 'data');
    }

    public function test_admin_can_ban_and_audit(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $target = $this->woman();
        Sanctum::actingAs($admin);

        $this->postJson("/api/admin/users/{$target->id}/status", ['status' => 'banned', 'reason' => 'scam'])
            ->assertOk()
            ->assertJsonPath('account_status', 'banned');

        $this->getJson("/api/admin/users/{$target->id}/actions")->assertOk()->assertJsonPath('data.0.action', 'status:banned');
    }
}
