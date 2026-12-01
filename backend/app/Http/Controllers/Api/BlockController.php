<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Block;
use App\Models\User;
use App\Services\ModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class BlockController extends Controller
{
    public function __construct(private ModerationService $moderation) {}

    /** GET /blocks — people I blocked (for the "Blocked accounts" settings list). */
    public function index(Request $request): JsonResponse
    {
        $blocks = Block::query()
            ->where('blocker_id', $request->user()->id)
            ->with('blocked:id,name')
            ->latest()
            ->get();

        return response()->json([
            'data' => $blocks->filter(fn (Block $b) => $b->blocked)->map(fn (Block $b) => [
                'user_id' => $b->blocked_id,
                'name' => $b->blocked->name,
                'blocked_at' => $b->created_at?->toIso8601String(),
            ])->values(),
        ]);
    }

    /** POST /blocks {user_id} */
    public function store(Request $request): JsonResponse
    {
        $me = $request->user();

        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id'), 'not_in:'.$me->id],
        ]);

        $this->moderation->block($me, User::findOrFail($data['user_id']));

        return response()->json(['message' => 'Blocked. You won\'t see each other again.'], 201);
    }

    /** DELETE /blocks/{user} — unblocking doesn't restore a deleted match or chat. */
    public function destroy(Request $request, int $user): Response
    {
        Block::where('blocker_id', $request->user()->id)->where('blocked_id', $user)->delete();

        return response()->noContent();
    }
}
