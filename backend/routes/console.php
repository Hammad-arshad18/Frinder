<?php

use App\Models\User;
use App\Services\AccountService;
use App\Services\ChatStyle;
use App\Services\Chemistry;
use App\Services\ConversationOutcomes;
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

Artisan::command('frinder:chemistry {--sync-only : Only update the outcome log; skip styles and training}', function (ConversationOutcomes $outcomes, ChatStyle $styles, Chemistry $chemistry) {
    $synced = $outcomes->sync();
    $pruned = $outcomes->prune();
    $this->info("Outcome log: {$synced} conversation(s) updated, {$pruned} expired row(s) deleted.");

    if ($this->option('sync-only')) {
        return;
    }

    $people = $styles->refreshAll();
    $model = $chemistry->retrain();

    if ($model === null) {
        $this->info("Chat styles refreshed for {$people} people. Not enough settled matches to train a chemistry model yet.");

        return;
    }

    $this->info("Chat styles refreshed for {$people} people. Chemistry model trained on {$model->params['labelled']} settled matches ("
        .$model->params['positives'].' real conversations); backtest: '.$model->metrics['verdict'].'.');
    $this->line($model->active
        ? (config('frinder.chemistry.ranking') ? 'The model is live in the deck.' : 'The model is ready. Set FRINDER_CHEMISTRY_RANKING=true to use it in the deck.')
        : 'The model has not proved itself yet, so the deck is unchanged.');
})->purpose('Update the conversation outcome log, re-learn chat styles and retrain the chemistry model');

Artisan::command('frinder:evaluate-matching {--holdout=0.2 : Share of the newest swipes to predict} {--days=30 : Window for live rates}', function (MatchingMetrics $metrics) {
    $live = $metrics->live((int) $this->option('days'));
    $test = $metrics->backtest((float) $this->option('holdout'));
    $chem = $metrics->chemistryBacktest();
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
    } else {
        $this->table(['Measure', 'Value'], [
            ['Like prediction AUC (0.5 = coin flip, 1.0 = perfect)', $test['like_auc'] ?? 'n/a'],
            ['Like rate overall', $pct($test['like_base_rate'])],
            ['Like rate in the top 25% predicted', $pct($test['like_top_quarter_rate'])],
            ['Pairs where both decided', $test['pairs']],
            ['Match prediction AUC', $test['match_auc'] ?? 'n/a'],
            ['Match rate overall', $pct($test['match_base_rate'])],
            ['Match rate in the top 25% predicted', $pct($test['match_top_quarter_rate'])],
        ]);
    }

    $this->line('<options=bold>Conversation chemistry</> (learn from older matches, predict the newest '.$chem['test'].')');
    $this->table(['Measure', 'Value'], [
        ['Settled matches to learn from', $chem['labelled'].' (needs '.config('frinder.chemistry.min_labelled').')'],
        ['Of those, real conversations', $chem['positives'].' (needs '.config('frinder.chemistry.min_positives').')'],
        ['AUC from each person\'s own habits', $chem['auc_main'] ?? 'n/a'],
        ['AUC with chemistry added', $chem['auc_chemistry'] ?? 'n/a'],
        ['Gain from chemistry', $chem['auc_gain'] ?? 'n/a'],
        ['Best gain from scrambled pairings (chance)', $chem['null_gain_max'] ?? 'n/a'],
        ['Real-conversation rate in the top 25% predicted', $pct($chem['top_quarter_rate'])],
        ['Backtest verdict', match ($chem['verdict']) {
            'ready' => 'ready: chemistry predicts real conversations',
            'no_gain' => 'no gain: chemistry adds nothing beyond chance yet',
            'inconclusive' => 'inconclusive: too few recent matches to test on',
            default => 'no data yet',
        }],
        ['Model live in the deck', $chem['model_active'] && $chem['ranking_enabled'] ? 'yes, trained '.$chem['model_trained_at'] : ($chem['model_active'] ? 'ready, but FRINDER_CHEMISTRY_RANKING is off' : 'no')],
        ['Real conversations, pairs chemistry may adjust (last '.$chem['days'].' days)', $pct($chem['adjusted_rate']).' of '.$chem['adjusted_pairs']],
        ['Real conversations, control pairs', $pct($chem['control_rate']).' of '.$chem['control_pairs']],
    ]);
})->purpose('Measure how often likes become matches and conversations, and backtest the match and chemistry models');

Schedule::command('frinder:refresh-signals')->dailyAt('04:00');
Schedule::command('frinder:purge-deleted')->dailyAt('03:00');
// After the purge (so deleted accounts are gone) and before signals are refreshed.
Schedule::command('frinder:chemistry')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('auth:clear-resets')->everyFifteenMinutes();
