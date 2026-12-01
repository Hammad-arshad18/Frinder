<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\EvaluateTrust;
use App\Models\Report;
use App\Models\User;
use App\Services\ModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function __construct(private ModerationService $moderation) {}

    /** POST /reports {user_id, reason, details?, photo_id?, message_id?} — anonymous to the reported person. */
    public function store(Request $request): JsonResponse
    {
        $me = $request->user();

        $data = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id'), 'not_in:'.$me->id],
            'reason' => ['required', Rule::in(Report::REASONS)],
            'details' => ['nullable', 'string', 'max:1000', Rule::requiredIf($request->input('reason') === 'other')],
            'photo_id' => ['sometimes', 'nullable', 'integer'],
            'message_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $reported = User::findOrFail($data['user_id']);
        $this->moderation->report($me, $reported, $data);
        EvaluateTrust::soon($reported->id);

        return response()->json([
            'message' => 'Thanks for telling us. Your report is anonymous and our team will review it. You won\'t see this person again.',
        ], 201);
    }
}
