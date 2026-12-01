<?php

namespace App\Services;

use App\Models\Consent;
use App\Models\MatchOutcome;
use App\Models\MatchRecord;
use App\Models\Message;
use App\Models\ModerationAction;
use App\Models\Photo;
use App\Models\User;
use App\Models\UserSignal;
use Illuminate\Support\Facades\DB;

class AccountService
{
    /** Record ToS / privacy / 18+ acceptance as proof for app-store and GDPR audits. */
    public function recordConsents(User $user, ?string $ip): void
    {
        $versions = [
            'terms' => config('frinder.legal.terms_version'),
            'privacy' => config('frinder.legal.privacy_version'),
            'age_18' => '1',
        ];

        foreach ($versions as $type => $version) {
            $user->consents()->create([
                'type' => $type,
                'version' => $version,
                'ip' => $ip,
                'accepted_at' => now(),
            ]);
        }
    }

    /**
     * Soft delete: the account vanishes from decks, matches and chats immediately,
     * every token is revoked, and the purge job hard-deletes it after the grace window.
     */
    public function delete(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            $user->pushTokens()->delete();
            $user->matches()->get()->each(function (MatchRecord $match) use ($user) {
                app(ConversationOutcomes::class)->close($match, $user->id, MatchOutcome::ENDED_ACCOUNT_DELETED);
                $match->delete();
            });
            $user->delete();
        });
    }

    /** Hard-delete accounts past the grace window. Moderation audit rows survive, anonymised. */
    public function purgeExpired(): int
    {
        $cutoff = now()->subDays(config('frinder.accounts.purge_after_days'));
        $count = 0;

        User::onlyTrashed()->where('deleted_at', '<=', $cutoff)->chunkById(100, function ($users) use (&$count) {
            foreach ($users as $user) {
                $this->purge($user);
                $count++;
            }
        });

        return $count;
    }

    public function purge(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user->photos()->get()->each->delete(); // removes files too
            Message::withTrashed()->where('sender_id', $user->id)->forceDelete();
            ModerationAction::record(null, $user->id, 'account:purged');
            $user->forceDelete();
        });
    }

    /** GDPR/CCPA data export: everything tied to the user, in one JSON document. */
    public function export(User $user): array
    {
        $user->load(['photos', 'consents', 'pushTokens']);

        return [
            'generated_at' => now()->toIso8601String(),
            'account' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'birthdate' => $user->birthdate?->toDateString(),
                'gender' => $user->gender,
                'interested_in' => $user->interested_in,
                'bio' => $user->bio,
                'city' => $user->city,
                'job_title' => $user->job_title,
                'relationship_goal' => $user->relationship_goal,
                'height_cm' => $user->height_cm,
                'paused_at' => $user->paused_at?->toIso8601String(),
                'interests' => $user->interests,
                'prompts' => $user->prompts,
                'approximate_location' => $user->latitude === null ? null : [
                    'latitude' => $user->latitude,
                    'longitude' => $user->longitude,
                    'updated_at' => $user->location_updated_at?->toIso8601String(),
                ],
                'preferences' => [
                    'max_distance_km' => $user->max_distance_km,
                    'age_min' => $user->age_min,
                    'age_max' => $user->age_max,
                    'notifications' => $user->notificationPreferences(),
                    'filters' => $user->discoveryFilters(),
                ],
                'privacy' => [...$user->privacyPreferences(), 'incognito' => (bool) $user->incognito],
                'password_changed_at' => $user->password_changed_at?->toIso8601String(),
                'created_at' => $user->created_at?->toIso8601String(),
                'last_login_at' => $user->last_login_at?->toIso8601String(),
            ],
            'photos' => $user->photos->map(fn (Photo $p) => [
                'id' => $p->id,
                'url' => $p->urlFor('full'),
                'status' => $p->status,
                'uploaded_at' => $p->created_at?->toIso8601String(),
            ]),
            'swipes' => $user->swipesGiven()->get(['swiped_id', 'type', 'created_at'])->map(fn ($s) => [
                'user_id' => $s->swiped_id,
                'type' => $s->type,
                'at' => $s->created_at?->toIso8601String(),
            ]),
            'matches' => $user->matches()->get()->map(fn ($m) => [
                'match_id' => $m->id,
                'user_id' => $m->otherUserId($user->id),
                'matched_at' => $m->created_at?->toIso8601String(),
            ]),
            'messages_sent' => $user->messages()->get(['conversation_id', 'body', 'created_at'])->map(fn ($m) => [
                'conversation_id' => $m->conversation_id,
                'body' => $m->body,
                'sent_at' => $m->created_at?->toIso8601String(),
            ]),
            // Numbers-only summaries of your chats, kept so matching can learn which conversations work.
            'conversation_statistics' => MatchOutcome::query()
                ->where(fn ($q) => $q->where('user_one_id', $user->id)->orWhere('user_two_id', $user->id))
                ->get()
                ->map(fn (MatchOutcome $o) => [
                    'user_id' => $o->otherUserId($user->id),
                    'matched_at' => $o->matched_at->toIso8601String(),
                    'ended_at' => $o->ended_at?->toIso8601String(),
                    'ended_reason' => $o->ended_reason,
                    'you' => $o->sideFor($user->id),
                ]),
            'chat_style' => UserSignal::find($user->id)?->style,
            'blocks' => $user->blocksGiven()->pluck('blocked_id'),
            'reports_filed' => $user->reportsFiled()->get(['reported_id', 'reason', 'status', 'created_at']),
            'consents' => $user->consents->map(fn (Consent $c) => [
                'type' => $c->type,
                'version' => $c->version,
                'accepted_at' => $c->accepted_at->toIso8601String(),
            ]),
            'devices' => $user->pushTokens->map(fn ($t) => ['platform' => $t->platform, 'registered_at' => $t->created_at?->toIso8601String()]),
            'sessions' => $user->tokens()->get(['name', 'last_used_at', 'created_at'])->map(fn ($t) => [
                'device' => $t->name,
                'signed_in_at' => $t->created_at?->toIso8601String(),
                'last_used_at' => $t->last_used_at?->toIso8601String(),
            ]),
        ];
    }
}
