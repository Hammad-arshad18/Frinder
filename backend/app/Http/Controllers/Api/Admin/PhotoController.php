<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Photo;
use App\Services\ModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PhotoController extends Controller
{
    public function __construct(private ModerationService $moderation) {}

    /** GET /admin/photos — the pending review queue, oldest first. */
    public function index(): JsonResponse
    {
        $photos = Photo::query()
            ->where('status', Photo::STATUS_PENDING)
            ->with('user:id,name')
            ->oldest()
            ->paginate(50);

        return response()->json([
            'data' => collect($photos->items())->map(fn (Photo $p) => [
                'id' => $p->id,
                'user_id' => $p->user_id,
                'user_name' => $p->user?->name,
                'url' => $p->urlFor('medium'),
                'uploaded_at' => $p->created_at?->toIso8601String(),
            ]),
            'meta' => ['total' => $photos->total()],
        ]);
    }

    /** POST /admin/photos/{photo}/review {decision: approve|reject, reason?} */
    public function review(Request $request, Photo $photo): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->moderation->reviewPhoto($request->user(), $photo, $data['decision'] === 'approve', $data['reason'] ?? null);

        return response()->json(['id' => $photo->id, 'status' => $photo->status]);
    }
}
