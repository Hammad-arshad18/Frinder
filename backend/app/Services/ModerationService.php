<?php

namespace App\Services;

use App\Events\MatchRemoved;
use App\Models\Block;
use App\Models\MatchOutcome;
use App\Models\Message;
use App\Models\ModerationAction;
use App\Models\Photo;
use App\Models\Report;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ModerationService
{
    /**
     * File a report and apply the automatic safety rules:
     *  - the reporter never sees the reported person again (implicit block, also ends any match/chat);
     *  - a reported photo is hidden pending review;
     *  - an "underage" report suspends the account immediately;
     *  - enough distinct open reports shadowban the account until a human reviews it.
     */
    public function report(User $reporter, User $reported, array $data): Report
    {
        return DB::transaction(function () use ($reporter, $reported, $data) {
            $evidence = [];

            if (! empty($data['message_id'])) {
                $message = Message::find($data['message_id']);
                if ($message && $message->sender_id === $reported->id) {
                    $evidence['message'] = ['id' => $message->id, 'body' => $message->body, 'sent_at' => $message->created_at?->toIso8601String()];
                } else {
                    $data['message_id'] = null;
                }
            }

            if (! empty($data['photo_id'])) {
                $photo = Photo::find($data['photo_id']);
                if ($photo && $photo->user_id === $reported->id) {
                    $evidence['photo'] = ['id' => $photo->id, 'path' => $photo->path, 'url' => $photo->url];
                } else {
                    $data['photo_id'] = null;
                }
            }

            $report = Report::create([
                'reporter_id' => $reporter->id,
                'reported_id' => $reported->id,
                'photo_id' => $data['photo_id'] ?? null,
                'message_id' => $data['message_id'] ?? null,
                'reason' => $data['reason'],
                'details' => $data['details'] ?? null,
                'evidence' => $evidence ?: null,
            ]);

            $this->block($reporter, $reported, MatchOutcome::ENDED_REPORT);

            if ($report->photo_id) {
                Photo::whereKey($report->photo_id)
                    ->where('user_id', $reported->id)
                    ->where('status', Photo::STATUS_APPROVED)
                    ->update(['status' => Photo::STATUS_PENDING]);
            }

            if ($report->reason === 'underage') {
                $this->setStatus(null, $reported, User::STATUS_SUSPENDED, 'Reported as underage — pending review', [
                    'report_id' => $report->id,
                ]);
            } elseif ($reported->account_status === User::STATUS_ACTIVE) {
                $distinctReporters = Report::query()
                    ->where('reported_id', $reported->id)
                    ->where('status', Report::STATUS_OPEN)
                    ->distinct()
                    ->count('reporter_id');

                if ($distinctReporters >= Report::SHADOWBAN_THRESHOLD) {
                    $this->setStatus(null, $reported, User::STATUS_SHADOWBANNED, "{$distinctReporters} open reports — pending review", [
                        'report_id' => $report->id,
                    ]);
                }
            }

            return $report;
        });
    }

    /**
     * Blocking hides both people from each other everywhere and ends their match + chat.
     *
     * @param  string  $reason  why the match ended, for the outcome log (a report blocks too)
     */
    public function block(User $blocker, User $blocked, string $reason = MatchOutcome::ENDED_BLOCK): Block
    {
        $removed = [];

        $block = DB::transaction(function () use ($blocker, $blocked, $reason, &$removed) {
            $block = Block::firstOrCreate(['blocker_id' => $blocker->id, 'blocked_id' => $blocked->id]);

            $blocker->matches()
                ->where(fn ($q) => $q->where('user_one_id', $blocked->id)->orWhere('user_two_id', $blocked->id))
                ->with('conversation')
                ->get()
                ->each(function ($match) use ($blocker, $reason, &$removed) {
                    $removed[] = new MatchRemoved($match->id, $match->conversation?->id, [$match->user_one_id, $match->user_two_id]);
                    app(ConversationOutcomes::class)->close($match, $blocker->id, $reason);
                    $match->delete(); // cascades to conversation + messages
                });

            return $block;
        });

        foreach ($removed as $event) {
            app(Realtime::class)->send($event);
        }

        return $block;
    }

    public function setStatus(?User $actor, User $target, string $status, ?string $reason = null, array $meta = []): void
    {
        $previous = $target->account_status;

        $target->forceFill(['account_status' => $status, 'status_reason' => $reason])->save();

        if (in_array($status, [User::STATUS_SUSPENDED, User::STATUS_BANNED], true)) {
            $target->tokens()->where('name', '!=', 'support')->delete();
        }

        ModerationAction::record($actor, $target->id, "status:{$status}", $reason, $meta + ['previous' => $previous]);
    }

    public function reviewPhoto(?User $actor, Photo $photo, bool $approve, ?string $reason = null): Photo
    {
        $photo->forceFill([
            'status' => $approve ? Photo::STATUS_APPROVED : Photo::STATUS_REJECTED,
            'rejection_reason' => $approve ? null : ($reason ?? 'Does not meet the photo guidelines'),
        ])->save();

        ModerationAction::record($actor, $photo->user_id, $approve ? 'photo:approve' : 'photo:reject', $reason, [
            'photo_id' => $photo->id,
        ]);

        return $photo;
    }

    /** Placeholder for an NSFW scorer. Without one configured, approval depends on config. */
    public function screenUpload(Photo $photo): void
    {
        if (config('frinder.photos.auto_approve')) {
            $this->reviewPhoto(null, $photo, true, 'auto-approved (no scorer configured)');
        }
    }
}
