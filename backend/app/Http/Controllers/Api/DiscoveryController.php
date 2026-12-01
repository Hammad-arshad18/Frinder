<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Swipe;
use App\Models\User;
use App\Services\DiscoveryService;
use App\Services\MatchScorer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DiscoveryController extends Controller
{
    public function __construct(private DiscoveryService $discovery, private MatchScorer $scorer) {}

    /** GET /discover?cursor=&limit= — the ranked swipe deck. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cursor' => ['sometimes', 'nullable', 'string', 'max:200'],
            'limit' => ['sometimes', 'integer', 'between:1,50'],
        ]);

        $page = $this->discovery->deck($request->user(), $data['cursor'] ?? null, $data['limit'] ?? null);

        return response()->json([
            'data' => UserResource::collection($page['items'])->resolve($request),
            'next_cursor' => $page['next_cursor'],
        ]);
    }

    /**
     * GET /users/{user} — read-only profile. 404 unless the profile could legitimately reach the
     * viewer (see User::canBeViewedBy), so ids can't be walked to read hidden or incognito people.
     */
    public function show(Request $request, User $user): UserResource
    {
        $me = $request->user();

        abort_unless($user->canBeViewedBy($me), 404);

        $user->load('photos');
        $user->super_liked_you = $user->id !== $me->id && Swipe::query()
            ->where('swiper_id', $user->id)
            ->where('swiped_id', $me->id)
            ->where('type', Swipe::SUPER_LIKE)
            ->exists();

        if ($user->id !== $me->id) {
            $user->match_insight = $this->scorer->insightFor($me, $user);
        }

        return new UserResource($user);
    }
}
