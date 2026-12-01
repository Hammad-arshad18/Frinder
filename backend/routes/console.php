<?php

use App\Models\User;
use App\Services\AccountService;
use App\Services\MatchingMetrics;
use App\Services\MatchSignals;
use App\Services\TrustService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('frinder:purge-deleted', function (AccountService $accounts) {
    $count = $accounts->purgeExpired();
    $this->info("Purged {$count} account(s) past the deletion grace window.");
})->purpose('Hard-delete accounts that were soft-deleted more than 30 days ago');

Artisan::command('frinder:make-admin {email}', function (string $email) {
    $user = User::where('email', strtolower($email))->firstOrFail();
    $user->forceFill(['is_admin' => true])->save();
    $this->info("{$user->email} is now a moderator.");
})->purpose('Grant moderator access to an account');

Artisan::command('frinder:refresh-signals {--user= : Only this user id}', function (MatchSignals $signals, TrustService $trust) {
    $query = User::query()->whereIn('account_status', [User::STATUS_ACTIVE, User::STATUS_SHADOWBANNED])
        ->when($this->option('user'), fn ($q, $id) => $q->whereKey($id));

    $done = 0;
    $risky = 0;
    $query->chunkById(200, function ($users) use ($signals, $trust, &$done, &$risky) {
        foreach ($users as $user) {
            $signals->refresh($user);
            $risky += $trust->refresh($user) >= TrustService::WATCH ? 1 : 0;
            $done++;
        }
    });

    $this->info("Refreshed match signals and risk for {$done} account(s); {$risky} flagged for review (risk 30+).");
})->purpose('Re-learn everyone\'s taste and responsiveness and re-run the scam checks');

Artisan::command('frinder:evaluate-matching {--holdout=0.2 : Share of the newest swipes to predict} {--days=30 : Window for live rates}', function (MatchingMetrics $metrics) {
    $live = $metrics->live((int) $this->option('days'));
    $test = $metrics->backtest((float) $this->option('holdout'));
    $pct = fn ($v) => $v === null ? 'n/a' : number_format($v * 100, 1).'%';

    $this->line('<options=bold>What happened</> (last '.$live['days'].' days)');
    $this->table(['Measure', 'Value'], [
        ['Likes sent', $live['likes_sent']],
        ['Likes that became a match', $pct($live['like_to_match_rate'])],
        ['Matches', $live['matches']],
        ['Matches where someone wrote', $pct($live['conversation_started_rate'])],
        ['Matches where both wrote (connected)', $pct($live['connected_rate'])],
        ['Median minutes to first message', $live['median_minutes_to_first_message'] ?? 'n/a'],
        ['Median minutes to a reply', $live['median_minutes_to_reply'] ?? 'n/a'],
    ]);

    $this->line('<options=bold>How well the model predicts</> (learn from older swipes, predict the newest '.$test['test'].')');
    if (! $test['test']) {
        $this->warn('Not enough swipes yet. Needs at least 100.');

        return;
    }
    $this->table(['Measure', 'Value'], [
        ['Like prediction AUC (0.5 = coin flip, 1.0 = perfect)', $test['like_auc'] ?? 'n/a'],
        ['Like rate overall', $pct($test['like_base_rate'])],
        ['Like rate in the top 25% predicted', $pct($test['like_top_quarter_rate'])],
        ['Pairs where both decided', $test['pairs']],
        ['Match prediction AUC', $test['match_auc'] ?? 'n/a'],
        ['Match rate overall', $pct($test['match_base_rate'])],
        ['Match rate in the top 25% predicted', $pct($test['match_top_quarter_rate'])],
    ]);
})->purpose('Measure how often likes become matches and conversations, and backtest the match model');

Schedule::command('frinder:refresh-signals')->dailyAt('04:00');
Schedule::command('frinder:purge-deleted')->dailyAt('03:00');
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('auth:clear-resets')->everyFifteenMinutes();
