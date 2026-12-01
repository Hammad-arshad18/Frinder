<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\MatchSignals;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/** Re-learns one person's taste and responsiveness after they've swiped or chatted for a while. */
class RefreshUserSignals implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $userId) {}

    /** At most every ten minutes per person; the next deck load refreshes inline if it's needed sooner. */
    public static function soon(int $userId): void
    {
        if (Cache::add("signals-refresh:{$userId}", true, 600)) {
            static::dispatch($userId);
        }
    }

    public function handle(MatchSignals $signals): void
    {
        if ($user = User::find($this->userId)) {
            $signals->refresh($user);
        }
    }
}
