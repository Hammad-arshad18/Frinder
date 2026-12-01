<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\MatchingMetrics;
use App\Services\TrustService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TrustController extends Controller
{
    /** GET /admin/risk?min=30 — accounts the scam checks are worried about, riskiest first. */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['min' => ['sometimes', 'integer', 'between:1,100']]);

        $users = User::query()
            ->where('risk_score', '>=', $data['min'] ?? TrustService::WATCH)
            ->orderByDesc('risk_score')
            ->orderByDesc('risk_checked_at')
            ->limit(100)
            ->get(['id', 'name', 'email', 'account_status', 'risk_score', 'risk_reasons', 'risk_checked_at', 'created_at']);

        return response()->json([
            'data' => $users->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'account_status' => $u->account_status,
                'risk_score' => $u->risk_score,
                'risk_reasons' => $u->risk_reasons ?? [],
                'risk_checked_at' => $u->risk_checked_at?->toIso8601String(),
                'created_at' => $u->created_at?->toIso8601String(),
            ]),
        ]);
    }

    /** POST /admin/users/{user}/risk — re-run the checks now. */
    public function evaluate(User $user, TrustService $trust): JsonResponse
    {
        $trust->refresh($user);
        $user->refresh();

        return response()->json([
            'id' => $user->id,
            'risk_score' => $user->risk_score,
            'risk_reasons' => $user->risk_reasons ?? [],
            'account_status' => $user->account_status,
        ]);
    }

    /** GET /admin/metrics/matching?days=30 — like-to-match and connected rates. */
    public function metrics(Request $request, MatchingMetrics $metrics): JsonResponse
    {
        $data = $request->validate(['days' => ['sometimes', 'integer', 'between:1,365']]);

        return response()->json($metrics->live($data['days'] ?? 30));
    }
}
