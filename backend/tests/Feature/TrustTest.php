<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MatchRecord;
use App\Models\ModerationAction;
use App\Models\Photo;
use App\Models\Swipe;
use App\Models\User;
use App\Services\ContentFilter;
use App\Services\TrustService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrustTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    private function chatWith(User $a, User $b): Conversation
    {
        return MatchRecord::between($a->id, $b->id)->conversation;
    }

    private function send(Conversation $conversation, string $body)
    {
        return $this->postJson("/api/conversations/{$conversation->id}/messages", ['body' => $body]);
    }

    private function codes(User $user): array
    {
        return array_column(app(TrustService::class)->evaluate($user)['reasons'], 'code');
    }

    public function test_the_filter_spots_scam_moves_without_flagging_normal_chat(): void
    {
        $filter = app(ContentFilter::class);

        $this->assertContains('money', $filter->inspect('Can you send me a Steam card? I will pay you back'));
        $this->assertContains('money', $filter->inspect('My uncle showed me a crypto trading platform, guaranteed profit'));
        $this->assertContains('off_platform', $filter->inspect('I rarely use this app, add me on WhatsApp'));
        $this->assertContains('crypto_address', $filter->inspect('send to 0x52908400098527886E0F7030069857D2E4169EE7'));

        foreach ([
            'Want to grab coffee on Friday?',
            'I just booked a plane ticket to Istanbul!',
            'Haha I was snapping photos all day',
            'Do you play any games?',
        ] as $clean) {
            $this->assertSame([], $filter->inspect($clean), $clean);
        }
    }

    public function test_the_recipient_sees_a_safety_notice_and_the_sender_a_warning(): void
    {
        $scammer = $this->woman();
        $me = $this->man();
        $chat = $this->chatWith($me, $scammer);

        Sanctum::actingAs($scammer);
        $this->send($chat, 'My mum is in hospital, could you send money for the hospital bill?')
            ->assertCreated()
            ->assertJsonPath('data.safety_notice', null)
            ->assertJsonPath('warning', 'Frinder will never ask you for money, and nobody on it should either. Keep money out of your chats.');

        Sanctum::actingAs($me);
        $this->getJson("/api/conversations/{$chat->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.safety_notice', 'This mentions money. Never send money, gift cards or crypto to someone you haven\'t met in person.');
    }

    public function test_a_copy_paste_off_platform_script_gets_the_account_hidden(): void
    {
        $scammer = $this->woman();
        $victims = collect(range(1, 4))->map(fn () => $this->man());

        Sanctum::actingAs($scammer);
        foreach ($victims as $i => $victim) {
            $this->send($this->chatWith($scammer, $victim), "Hi dear {$i}! I rarely use this app, text me on WhatsApp +44 7700 900{$i}23")->assertCreated();
        }

        $scammer->refresh();
        $this->assertContains('copy_paste', array_column($scammer->risk_reasons, 'code'));
        $this->assertContains('off_platform', array_column($scammer->risk_reasons, 'code'));
        $this->assertGreaterThanOrEqual(TrustService::LIMIT, $scammer->risk_score);
        $this->assertTrue(ModerationAction::where('target_user_id', $scammer->id)->where('action', 'risk:limited')->exists());

        // A new man nearby never sees her.
        Sanctum::actingAs($this->man());
        $this->assertNotContains($scammer->id, array_column($this->getJson('/api/discover')->json('data'), 'id'));
    }

    public function test_enough_signals_shadowban_until_a_moderator_says_otherwise(): void
    {
        $scammer = $this->woman(['created_at' => now()->subHours(5)]);
        $victims = collect(range(1, 4))->map(fn () => $this->man());

        Sanctum::actingAs($scammer);
        foreach ($victims as $victim) {
            $this->send($this->chatWith($scammer, $victim), 'I rarely use this app, add me on telegram. I can teach you my bitcoin trading platform, guaranteed profit')
                ->assertCreated();
        }

        // The hourly cap on flagged messages already stops the fifth and sixth pitch.
        $this->send($this->chatWith($scammer, $this->man()), 'add me on telegram')->assertCreated();
        $this->send($this->chatWith($scammer, $this->man()), 'add me on telegram')->assertStatus(429);

        $scammer->refresh();
        $this->assertSame(User::STATUS_SHADOWBANNED, $scammer->account_status);
        $this->assertGreaterThanOrEqual(TrustService::SHADOWBAN, $scammer->risk_score);

        // A moderator reviews and restores the account: automatic limits stay off it.
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        Sanctum::actingAs($admin);

        $this->getJson('/api/admin/risk')->assertOk()->assertJsonPath('data.0.id', $scammer->id);
        $this->postJson("/api/admin/users/{$scammer->id}/status", ['status' => 'active', 'reason' => 'Verified by video call'])->assertOk();
        $this->postJson("/api/admin/users/{$scammer->id}/risk")
            ->assertOk()
            ->assertJsonPath('account_status', 'active')
            ->assertJsonPath('risk_score', TrustService::LIMIT - 1);
    }

    public function test_liking_everyone_at_speed_is_a_signal(): void
    {
        $bot = $this->man();
        foreach (range(1, 40) as $i) {
            Swipe::create(['swiper_id' => $bot->id, 'swiped_id' => $this->woman()->id, 'type' => Swipe::LIKE]);
        }

        $this->assertContains('likes_everyone', $this->codes($bot));
        $this->assertNotContains('likes_everyone', $this->codes($this->man()));
    }

    public function test_contact_details_are_rejected_from_profiles(): void
    {
        Sanctum::actingAs($this->man());

        $this->putJson('/api/profile', ['bio' => 'Call me on +92 300 1234567'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('bio');
        $this->putJson('/api/profile', ['prompts' => [['question' => 'Find me', 'answer' => 'instagram.com/someone']]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('prompts.0.answer');
        $this->putJson('/api/profile', ['bio' => 'Engineer, runner, terrible cook.'])->assertOk();
    }

    public function test_the_same_photo_on_two_accounts_is_caught(): void
    {
        Storage::fake('public');
        $path = $this->detailedImage();

        $original = $this->woman();
        $copycat = $this->woman();

        foreach ([$original, $copycat] as $user) {
            Sanctum::actingAs($user);
            $this->post('/api/profile/photos', ['image' => new UploadedFile($path, 'me.png', 'image/png', null, true)], ['Accept' => 'application/json'])
                ->assertOk();
        }

        $this->assertNotNull(Photo::where('user_id', $copycat->id)->value('dhash'));
        $this->assertContains('duplicate_photo', array_column($copycat->fresh()->risk_reasons, 'code'));
    }

    public function test_risk_list_is_for_moderators_only(): void
    {
        Sanctum::actingAs($this->man());
        $this->getJson('/api/admin/risk')->assertForbidden();
        $this->getJson('/api/admin/metrics/matching')->assertForbidden();
    }

    /** A picture with real structure (flat test images have no fingerprint). */
    private function detailedImage(): string
    {
        $image = imagecreatetruecolor(300, 300);
        for ($x = 0; $x < 300; $x += 20) {
            for ($y = 0; $y < 300; $y += 20) {
                $shade = ($x * 7 + $y * 13) % 256;
                imagefilledrectangle($image, $x, $y, $x + 19, $y + 19, imagecolorallocate($image, $shade, 255 - $shade, ($x + $y) % 256));
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'frinder').'.png';
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }
}
