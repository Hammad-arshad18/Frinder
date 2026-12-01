<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Swipe;
use App\Services\LikesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LikeController extends Controller
{
    public function __construct(private LikesService $likes) {}

    /**
     * GET /likes — people who liked or super-liked me and are waiting for my answer.
     * Liking one back through POST /swipes matches as usual.
     */
    public function index(Request $request): JsonResponse
    {
        $me = $request->user();

        $data = $this->likes->list($me)->map(function (Swipe $swipe) use ($request) {
            $user = $swipe->swiper;
            $user->setRelation('photos', $user->approvedPhotos);

            return array_merge((new UserResource($user))->resolve($request), [
                'super_liked_you' => $swipe->type === Swipe::SUPER_LIKE,
                'liked_at' => $swipe->updated_at?->toIso8601String(),
            ]);
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => ['count' => $this->likes->count($me)],
        ]);
    }
}
