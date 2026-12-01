<?php

namespace App\Services;

use App\Models\MatchOutcome;
use App\Models\UserSignal;
use Carbon\CarbonInterface;

/**
 * How a person chats, as a handful of numbers built from their `match_outcomes` rows:
 *
 *   pace        how long they usually take to answer (median minutes)
 *   length      characters per message
 *   opener      share of their conversations they started
 *   curiosity   share of their messages that ask something
 *   burst       messages per turn (one long message, or several short ones in a row)
 *   expressive  share of their messages with an emoji
 *   hours       when they chat, as 24 shares that add up to 1 (UTC)
 *
 * These are raw values. Chemistry turns them into "more or less than people like you" scores.
 */
class ChatStyle
{
    public const TRAITS = ['pace', 'length', 'opener', 'curiosity', 'burst', 'expressive'];

    /** Below this there isn't enough to call it a style. */
    public const MIN_MESSAGES = 8;

    public const MIN_CONVERSATIONS = 2;

    /**
     * @param  iterable<MatchOutcome>  $outcomes  rows this person is part of
     * @param  int|null  $exceptId  leave this row out (training on a row must not see that row)
     * @param  CarbonInterface|null  $before  only use matches made before this moment (backtests)
     * @return array{messages: int, conversations: int, known: bool, pace: ?float, length: ?float, opener: ?float, curiosity: ?float, burst: ?float, expressive: ?float, hours: ?array}
     */
    public function fingerprint(int $userId, iterable $outcomes, ?int $exceptId = null, ?CarbonInterface $before = null): array
    {
        $messages = $chars = $questions = $emoji = $turns = 0;
        $conversations = $withMessages = $started = 0;
        $paces = [];
        $hours = array_fill(0, 24, 0);

        foreach ($outcomes as $outcome) {
            if ($outcome->id === $exceptId || ($before && $outcome->matched_at->gte($before))) {
                continue;
            }

            $side = $outcome->sideFor($userId);
            if ($side === null) {
                continue;
            }

            if ($outcome->first_sender_id !== null) {
                $withMessages++;
                $started += (int) $outcome->first_sender_id === $userId ? 1 : 0;
            }

            if (($side['messages'] ?? 0) === 0) {
                continue;
            }

            $conversations++;
            $messages += $side['messages'];
            $chars += $side['chars'] ?? 0;
            $questions += $side['questions'] ?? 0;
            $emoji += $side['emoji_messages'] ?? 0;
            $turns += $side['turns'] ?? 0;
            if (($side['reply_minutes_median'] ?? null) !== null) {
                $paces[] = (float) $side['reply_minutes_median'];
            }
            foreach ($side['hours'] ?? [] as $hour => $count) {
                $hours[$hour] += $count;
            }
        }

        sort($paces);

        return [
            'messages' => $messages,
            'conversations' => $conversations,
            'known' => $messages >= self::MIN_MESSAGES && $conversations >= self::MIN_CONVERSATIONS,
            'pace' => $paces ? $paces[intdiv(count($paces), 2)] : null,
            'length' => $messages ? round($chars / $messages, 2) : null,
            'opener' => $withMessages >= self::MIN_CONVERSATIONS ? round($started / $withMessages, 4) : null,
            'curiosity' => $messages ? round($questions / $messages, 4) : null,
            'burst' => $turns ? round($messages / $turns, 3) : null,
            'expressive' => $messages ? round($emoji / $messages, 4) : null,
            'hours' => $messages ? array_map(fn ($count) => round($count / $messages, 4), $hours) : null,
        ];
    }

    /**
     * Recompute and store everyone's style. Run nightly, never inline: deck scores must not
     * move between one page request and the next.
     */
    public function refreshAll(): int
    {
        $byUser = [];
        foreach (MatchOutcome::query()->whereNotNull('computed_at')->get() as $outcome) {
            $byUser[$outcome->user_one_id][] = $outcome;
            $byUser[$outcome->user_two_id][] = $outcome;
        }

        foreach ($byUser as $userId => $outcomes) {
            UserSignal::updateOrCreate(['user_id' => $userId], [
                'style' => $this->fingerprint($userId, $outcomes),
                'style_computed_at' => now(),
            ]);
        }

        // Someone whose rows have all expired no longer has a style.
        UserSignal::query()->whereNotNull('style')->whereNotIn('user_id', array_keys($byUser))
            ->update(['style' => null, 'style_computed_at' => now()]);

        return count($byUser);
    }
}
