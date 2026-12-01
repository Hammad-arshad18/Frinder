<?php

namespace App\Services;

use App\Models\Block;
use App\Models\Message;
use App\Models\ModerationAction;
use App\Models\Photo;
use App\Models\Report;
use App\Models\Swipe;
use App\Models\User;

/**
 * Scam and fake-account risk, 0-100, from behaviour rather than one bad word.
 *
 * Romance scams and bots look alike from the outside: they like everyone, paste the same
 * opener into many chats, push people to WhatsApp or Telegram within a few messages, bring
 * up money or crypto, use photos taken from someone else, and get blocked or reported a lot.
 * No single signal is proof, so each adds points and the total decides what happens:
 *
 *   30+  watch      shown less often in other people's decks
 *   50+  limited    hidden from decks and likes lists (existing chats keep working,
 *                   and the people in them see a safety notice under risky messages)
 *   80+  shadowban  account shadowbanned until a moderator reviews it
 *
 * Nothing here bans anyone permanently. Once a moderator restores an account
 * (status:active), automatic limits stay off it for 30 days.
 */
class TrustService
{
    public const WATCH = 30;

    public const LIMIT = User::RISK_HIDDEN;

    public const SHADOWBAN = 80;

    public function __construct(private ContentFilter $filter, private ModerationService $moderation) {}

    /** @return array{score: int, reasons: list<array{code: string, points: int}>} */
    public function evaluate(User $user): array
    {
        $reasons = array_values(array_filter([
            ...$this->swipeSignals($user),
            ...$this->messageSignals($user),
            $this->profileSignal($user),
            $this->photoSignal($user),
            ...$this->communitySignals($user),
        ]));

        $score = min(100, array_sum(array_column($reasons, 'points')));

        return ['score' => $score, 'reasons' => $reasons];
    }

    /** Evaluate and apply the result. Returns the stored score. */
    public function refresh(User $user): int
    {
        $user->refresh();
        $previous = (int) $user->risk_score;
        ['score' => $score, 'reasons' => $reasons] = $this->evaluate($user);

        $reviewed = ModerationAction::query()
            ->where('target_user_id', $user->id)
            ->where('action', 'status:'.User::STATUS_ACTIVE)
            ->whereNotNull('actor_id')
            ->where('created_at', '>=', now()->subDays(30))
            ->exists();

        // A moderator already looked at this person: keep scoring, but don't hide them again.
        $stored = $reviewed ? min($score, self::LIMIT - 1) : $score;

        $user->forceFill([
            'risk_score' => $stored,
            'risk_reasons' => $reasons ?: null,
            'risk_checked_at' => now(),
        ])->save();

        $summary = implode(', ', array_column($reasons, 'code'));

        if ($stored >= self::LIMIT && $previous < self::LIMIT) {
            ModerationAction::record(null, $user->id, 'risk:limited', "Risk {$stored}: {$summary}", ['reasons' => $reasons]);
        } elseif ($stored < self::LIMIT && $previous >= self::LIMIT) {
            ModerationAction::record(null, $user->id, 'risk:cleared', "Risk {$stored}", ['reasons' => $reasons]);
        }

        if ($stored >= self::SHADOWBAN && $user->account_status === User::STATUS_ACTIVE) {
            $this->moderation->setStatus(null, $user, User::STATUS_SHADOWBANNED, "Automatic scam signals: {$summary}", [
                'risk' => $stored,
                'reasons' => $reasons,
            ]);
        }

        return $stored;
    }

    // ---------------------------------------------------------------- signals

    /** Bots and scammers like everything, fast. Real people are choosy. */
    private function swipeSignals(User $user): array
    {
        $day = Swipe::query()->where('swiper_id', $user->id)->where('created_at', '>=', now()->subDay());
        $total = (clone $day)->count();
        $likes = (clone $day)->whereIn('type', Swipe::POSITIVE)->count();

        $burst = Swipe::query()
            ->where('swiper_id', $user->id)
            ->where('created_at', '>=', now()->subMinutes(15))
            ->count();

        return [
            $total >= 40 && $likes / $total >= 0.95 ? $this->reason('likes_everyone', 20) : null,
            $burst >= 150 ? $this->reason('swipe_speed', 15) : null,
        ];
    }

    private function messageSignals(User $user): array
    {
        $messages = Message::query()
            ->where('sender_id', $user->id)
            ->where('created_at', '>=', now()->subDays(7))
            ->orderBy('id')
            ->limit(1000)
            ->get(['id', 'conversation_id', 'body', 'safety_flags', 'created_at']);

        if ($messages->isEmpty()) {
            return [];
        }

        // The same script in many chats: same words once digits and punctuation are stripped.
        $copies = $messages
            ->where('created_at', '>=', now()->subDays(3))
            ->map(fn (Message $m) => ['print' => ContentFilter::fingerprint($m->body), 'conversation' => $m->conversation_id])
            ->filter(fn ($m) => mb_strlen($m['print']) >= 20)
            ->groupBy('print')
            ->map(fn ($group) => $group->pluck('conversation')->unique()->count())
            ->max() ?? 0;

        $flagged = fn (array $categories) => $messages
            ->filter(fn (Message $m) => array_intersect($m->safety_flags ?? [], $categories))
            ->pluck('conversation_id')
            ->unique()
            ->count();

        $money = $flagged(['money', 'crypto_address']);
        $offPlatform = $flagged(['off_platform', 'phone', 'email', 'link']);
        $crypto = $flagged(['crypto_address']);

        // Pushing off the app inside your first three messages of a chat is the classic opener.
        $early = $messages
            ->groupBy('conversation_id')
            ->filter(fn ($thread) => $thread->take(3)->contains(
                fn (Message $m) => array_intersect($m->safety_flags ?? [], ['off_platform', 'phone', 'email'])
            ))
            ->count();

        $conversations = $messages->pluck('conversation_id')->unique()->count();
        $newAccount = $user->created_at && $user->created_at->gt(now()->subHours(48));

        return [
            $copies >= 4 ? $this->reason('copy_paste', 30) : null,
            match (true) {
                $money >= 3 => $this->reason('money_talk', 30),
                $money === 2 => $this->reason('money_talk', 15),
                $money === 1 && $newAccount => $this->reason('money_talk', 10),
                default => null,
            },
            $crypto >= 1 ? $this->reason('crypto_address', 15) : null,
            match (true) {
                $offPlatform >= 4 => $this->reason('off_platform', 25),
                $offPlatform >= 2 => $this->reason('off_platform', 10),
                default => null,
            },
            $early >= 2 ? $this->reason('early_off_platform', 10) : null,
            $newAccount && $conversations >= 10 ? $this->reason('new_account_burst', 15) : null,
        ];
    }

    /** Contact details or money talk printed on the profile itself. */
    private function profileSignal(User $user): ?array
    {
        $text = implode("\n", array_filter([
            $user->bio,
            $user->job_title,
            ...array_map(fn ($p) => $p['answer'] ?? '', $user->prompts ?? []),
        ]));

        if ($text === '') {
            return null;
        }

        $flags = $this->filter->inspect($text);

        return array_intersect($flags, ['link', 'email', 'phone', 'crypto_address', 'money', 'off_platform'])
            ? $this->reason('contact_in_profile', 20)
            : null;
    }

    /** The same picture on another account: stolen photos are the core of a fake profile. */
    private function photoSignal(User $user): ?array
    {
        $hashes = Photo::query()->where('user_id', $user->id)->whereNotNull('dhash')->pluck('dhash');

        if ($hashes->isEmpty()) {
            return null;
        }

        $elsewhere = Photo::query()
            ->whereIn('dhash', $hashes)
            ->where('user_id', '!=', $user->id)
            ->whereHas('user')
            ->exists();

        return $elsewhere ? $this->reason('duplicate_photo', 40) : null;
    }

    private function communitySignals(User $user): array
    {
        $open = Report::query()->where('reported_id', $user->id)->where('status', Report::STATUS_OPEN);

        $reporters = (clone $open)->distinct()->count('reporter_id');
        $scamReporters = (clone $open)->whereIn('reason', ['scam', 'fake_profile', 'spam'])->distinct()->count('reporter_id');

        // Blocks from people who didn't also report (a report already blocks, so it would count twice).
        $quietBlocks = Block::query()
            ->where('blocked_id', $user->id)
            ->where('created_at', '>=', now()->subDays(14))
            ->whereNotIn('blocker_id', Report::query()->where('reported_id', $user->id)->whereNotNull('reporter_id')->select('reporter_id'))
            ->count();

        return [
            $reporters ? $this->reason('reports', min(45, 15 * $reporters)) : null,
            $scamReporters ? $this->reason('scam_reports', min(30, 10 * $scamReporters)) : null,
            $quietBlocks >= 3 ? $this->reason('blocked_often', 15) : null,
        ];
    }

    /** @return array{code: string, points: int} */
    private function reason(string $code, int $points): array
    {
        return ['code' => $code, 'points' => $points];
    }
}
