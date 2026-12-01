<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReportResource;
use App\Models\ModerationAction;
use App\Models\Report;
use App\Models\User;
use App\Services\ModerationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function __construct(private ModerationService $moderation) {}

    /** GET /admin/reports?status=open */
    public function index(Request $request): AnonymousResourceCollection
    {
        $status = $request->query('status', Report::STATUS_OPEN);

        return ReportResource::collection(
            Report::query()
                ->when($status !== 'all', fn ($q) => $q->where('status', $status))
                ->with(['reported', 'photo', 'message'])
                ->oldest()
                ->paginate(50)
        );
    }

    /**
     * POST /admin/reports/{report}/resolve {action: dismiss|warn|suspend|ban|restore, note?}
     * Every decision lands in moderation_actions with actor + timestamp.
     */
    public function resolve(Request $request, Report $report): ReportResource
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['dismiss', 'warn', 'suspend', 'ban', 'restore'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $admin = $request->user();
        $target = $report->reported;

        match ($data['action']) {
            'suspend' => $this->moderation->setStatus($admin, $target, User::STATUS_SUSPENDED, $data['note'] ?? 'Suspended after review'),
            'ban' => $this->moderation->setStatus($admin, $target, User::STATUS_BANNED, $data['note'] ?? 'Banned after review'),
            'restore' => $this->moderation->setStatus($admin, $target, User::STATUS_ACTIVE, $data['note'] ?? null),
            default => null,
        };

        // All open reports about this person are closed by the same decision.
        Report::query()
            ->where('reported_id', $target->id)
            ->where('status', Report::STATUS_OPEN)
            ->update([
                'status' => $data['action'] === 'dismiss' ? Report::STATUS_DISMISSED : Report::STATUS_RESOLVED,
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
            ]);

        // A dismissed pile-up lifts the automatic shadowban.
        if ($data['action'] === 'dismiss' && $target->account_status === User::STATUS_SHADOWBANNED) {
            $this->moderation->setStatus($admin, $target, User::STATUS_ACTIVE, 'Reports dismissed');
        }

        ModerationAction::record($admin, $target->id, "report:{$data['action']}", $data['note'] ?? null, ['report_id' => $report->id]);

        return new ReportResource($report->fresh(['reported', 'photo', 'message']));
    }
}
