<?php

namespace App\Http\Controllers\Api;

use App\Events\LikeReceived;
use App\Events\MatchCreated;
use App\Http\Controllers\Controller;
use App\Http\Resources\MatchResource;
use App\Http\Resources\UserResource;
use App\Jobs\EvaluateTrust;
use App\Jobs\RefreshUserSignals;
use App\Models\MatchRecord;
use App\Models\Swipe;
use App\Models\UsageCounter;
use App\Models\User;
use App\Notifications\NewMatch;
use App\Services\LikesService;
use App\Services\Realtime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SwipeController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $me = $request->user();

        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')->whereNull('deleted_at'), 'not_in:'.$me->id],
            'type' => ['required', Rule::in(Swipe::TYPES)],
        ]);

        $target = User::findOrFail($data['user_id']);

        if ($me->hasBlockBetween($target->id) || $target->account_status !== User::STATUS_ACTIVE) {
            throw ValidationException::withMessages(['user_id' => ['This profile is no longer available.']]);
        }

        if ($data['type'] === Swipe::SUPER_LIKE && UsageCounter::used($me, Swipe::SUPER_LIKE) >= Swipe::SUPER_LIKES_PER_DAY) {
            throw ValidationException::withMessages([
                'type' => ['You have used today\'s free super like. It resets at midnight UTC.'],
            ]);
        }

        $match = null;
        $isNewMatch = false;

        DB::transaction(function () use ($me, $target, $data, &$match, &$isNewMatch) {
            Swipe::updateOrCreate(
                ['swiper_id' => $me->id, 'swiped_id' => $target->id],
                ['type' => $data['type']]
            );

            if ($data['type'] === Swipe::SUPER_LIKE) {
                UsageCounter::bump($me, Swipe::SUPER_LIKE);
            }

            if ($data['type'] === Swipe::PASS) {
                return;
            }

            $likedBack = Swipe::where('swiper_id', $target->id)
                ->where('swiped_id', $me->id)
                ->whereIn('type', Swipe::POSITIVE)
                ->exists();

            if ($likedBack) {
                $match = MatchRecord::between($me->id, $target->id);
                $isNewMatch = $match->wasRecentlyCreated;
            }
        });

        RefreshUserSignals::soon($me->id);
        EvaluateTrust::soon($me->id);

        if ($match) {
            $match->load(['userOne.photos', 'userTwo.photos', 'conversation']);
            $match->setRelation('otherUser', $me->otherUser($match));

            if ($isNewMatch) {
                app(Realtime::class)->send(new MatchCreated($match));
                $target->notify(new NewMatch($match, $me));
                $me->notify(new NewMatch($match, $target));
            }
        } elseif ($data['type'] !== Swipe::PASS && app(LikesService::class)->isListed($target, $me)) {
            // Only when the like actually shows up in their likes list: never for shadowbanned
            // (or paused) likers, or when they already passed on me.
            app(Realtime::class)->send(new LikeReceived($me->id, $target->id, $data['type'] === Swipe::SUPER_LIKE));
        }

        return response()->json([
            'matched' => (bool) $match,
            'match' => $match ? new MatchResource($match) : null,
            'quota' => $this->quotaFor($me),
        ]);
    }

    /** GET /swipes/quota — the free daily allowances. */
    public function quota(Request $request): JsonResponse
    {
        return response()->json($this->quotaFor($request->user()));
    }

    /**
     * POST /swipes/rewind — undo the most recent swipe (once a day, within 24h).
     * A like that already produced a match can't be rewound; unmatch instead.
     */
    public function rewind(Request $request): JsonResponse
    {
        $me = $request->user();

        if (UsageCounter::used($me, 'rewind') >= Swipe::REWINDS_PER_DAY) {
            throw ValidationException::withMessages(['rewind' => ['You have used today\'s free rewind. It resets at midnight UTC.']]);
        }

        $swipe = Swipe::query()
            ->where('swiper_id', $me->id)
            ->where('updated_at', '>=', now()->subHours(Swipe::REWIND_WINDOW_HOURS))
            ->latest('updated_at')
            ->latest('id')
            ->first();

        if (! $swipe) {
            throw ValidationException::withMessages(['rewind' => ['There is no recent swipe to rewind.']]);
        }

        $matched = MatchRecord::query()
            ->where('user_one_id', min($me->id, $swipe->swiped_id))
            ->where('user_two_id', max($me->id, $swipe->swiped_id))
            ->exists();

        if ($matched) {
            throw ValidationException::withMessages(['rewind' => ['You already matched with this person — unmatch instead.']]);
        }

        $user = $swipe->swiped()->with('approvedPhotos')->first();

        DB::transaction(function () use ($me, $swipe) {
            $swipe->delete();
            UsageCounter::bump($me, 'rewind');
        });

        $user?->setRelation('photos', $user->approvedPhotos);

        return response()->json([
            'user' => $user ? new UserResource($user) : null,
            'type' => $swipe->type,
            'quota' => $this->quotaFor($me),
        ]);
    }

    /** @return array<string, mixed> */
    private function quotaFor(User $me): array
    {
        return [
            'super_likes_remaining' => max(0, Swipe::SUPER_LIKES_PER_DAY - UsageCounter::used($me, Swipe::SUPER_LIKE)),
            'rewinds_remaining' => max(0, Swipe::REWINDS_PER_DAY - UsageCounter::used($me, 'rewind')),
            'resets_at' => now()->utc()->addDay()->startOfDay()->toIso8601String(),
        ];
    }
}
