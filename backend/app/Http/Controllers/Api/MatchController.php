<?php

namespace App\Http\Controllers\Api;

use App\Events\MatchRemoved;
use App\Http\Controllers\Controller;
use App\Http\Resources\MatchResource;
use App\Models\MatchOutcome;
use App\Models\MatchRecord;
use App\Models\Message;
use App\Models\ModerationAction;
use App\Models\Swipe;
use App\Services\ConversationOutcomes;
use App\Services\Realtime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class MatchController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $me = $request->user();
        $blocked = $me->blockedUserIds();

        $matches = $me->matches()
            ->whereHas('userOne', fn ($q) => $q->visible())
            ->whereHas('userTwo', fn ($q) => $q->visible())
            ->with([
                'userOne.approvedPhotos', 'userTwo.approvedPhotos',
                'conversation' => fn ($q) => $q
                    ->with('latestMessage')
                    ->withCount(['messages as unread_count' => fn ($q) => $q
                        ->where('sender_id', '!=', $me->id)
                        ->whereNull('read_at')]),
            ])
            ->latest()
            ->get()
            ->reject(fn (MatchRecord $m) => $blocked->contains($m->otherUserId($me->id)))
            ->each(function (MatchRecord $match) use ($me) {
                $other = $me->otherUser($match);
                $other->setRelation('photos', $other->approvedPhotos);
                $match->setRelation('otherUser', $other);
            })
            ->values();

        return MatchResource::collection($matches);
    }

    /**
     * DELETE /matches/{match} — unmatch. Removes the match and its conversation for both people.
     * Both swipes become passes so neither profile reappears in the other's deck.
     */
    public function destroy(Request $request, MatchRecord $match): Response
    {
        Gate::authorize('delete', $match);

        $me = $request->user();
        $removed = new MatchRemoved($match->id, $match->conversation?->id, [$match->user_one_id, $match->user_two_id]);

        DB::transaction(function () use ($match, $me) {
            // Snapshot how the chat went (numbers only) before its messages are removed.
            app(ConversationOutcomes::class)->close($match, $me->id, MatchOutcome::ENDED_UNMATCH);

            foreach ([[$match->user_one_id, $match->user_two_id], [$match->user_two_id, $match->user_one_id]] as [$swiper, $swiped]) {
                Swipe::updateOrCreate(['swiper_id' => $swiper, 'swiped_id' => $swiped], ['type' => Swipe::PASS]);
            }

            if ($match->conversation) {
                Message::where('conversation_id', $match->conversation->id)->delete();
            }

            ModerationAction::record($me, $match->otherUserId($me->id), 'match:unmatch', null, ['match_id' => $match->id]);

            $match->delete();
        });

        app(Realtime::class)->send($removed);

        return response()->noContent();
    }
}
