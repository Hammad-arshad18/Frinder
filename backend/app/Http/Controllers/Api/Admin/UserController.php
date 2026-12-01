<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\ModerationAction;
use App\Models\User;
use App\Services\ModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function __construct(private ModerationService $moderation) {}

    /** POST /admin/users/{user}/status {status, reason?} */
    public function setStatus(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in([User::STATUS_ACTIVE, User::STATUS_SUSPENDED, User::STATUS_BANNED, User::STATUS_SHADOWBANNED])],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        abort_if($user->id === $request->user()->id, 422, 'You cannot moderate your own account.');

        $this->moderation->setStatus($request->user(), $user, $data['status'], $data['reason'] ?? null);

        return response()->json(['id' => $user->id, 'account_status' => $user->account_status]);
    }

    /** GET /admin/users/{user}/actions — audit trail for one account. */
    public function actions(User $user): JsonResponse
    {
        return response()->json([
            'data' => ModerationAction::query()
                ->where('target_user_id', $user->id)
                ->latest()
                ->limit(100)
                ->get(['id', 'actor_id', 'action', 'reason', 'meta', 'created_at']),
        ]);
    }
}
