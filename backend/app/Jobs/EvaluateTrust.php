<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\TrustService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Re-scores one account's scam risk. Queued so sending a message never waits on it. */
class EvaluateTrust implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $userId) {}

    /**
     * At most one evaluation per person per minute, run a minute after the first trigger so a
     * burst (ten copy-pasted openers in a row) is judged as a whole.
     */
    public static function soon(int $userId): void
    {
        if (Cache::add("trust-eval:{$userId}", true, 60)) {
            static::dispatch($userId)->delay(now()->addMinute());
        }
    }

    public function handle(TrustService $trust): void
    {
        Cache::forget("trust-eval:{$this->userId}");

        if ($user = User::find($this->userId)) {
            $trust->refresh($user);
        }
    }
}
