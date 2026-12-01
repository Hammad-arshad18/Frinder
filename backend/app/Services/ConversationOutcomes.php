<?php

namespace App\Services;

use App\Models\MatchOutcome;
use App\Models\MatchRecord;
use App\Models\Message;
use Carbon\CarbonInterface;

/**
 * Keeps a numbers-only record of how each match's conversation went (`match_outcomes`).
 *
 * The conversation is deleted when people unmatch, block or leave. Without this record the
 * only chats left to learn from would be the ones that worked. What is kept per person is
 * counts and timings: messages, characters, questions, emoji, turns, reply times and hours of
 * the day. Message text is read to count those things and is never copied.
 *
 * A match counts as a "real conversation" once both people have sent `min_messages_each`
 * messages with `min_turns` changes of speaker, or have swapped contact details after both
 * wrote. That has to happen within `horizon_days` of matching to count for training.
 */
class ConversationOutcomes
{
    /** Message safety flags that mean the pair took the chat somewhere else. */
    private const CONTACT_FLAGS = ['phone', 'off_platform'];

    /**
     * Pure summary of a conversation. `$messages` must be in sending order and expose
     * `sender_id`, `body`, `created_at` and `safety_flags`.
     *
     * @return array{side_one: array, side_two: array, turns: int, first_sender_id: ?int, first_message_at: ?CarbonInterface, last_message_at: ?CarbonInterface, resonant_at: ?CarbonInterface, contact_exchanged: bool}
     */
    public function summarise(iterable $messages, int $userOneId): array
    {
        $minEach = (int) config('frinder.chemistry.min_messages_each');
        $minTurns = (int) config('frinder.chemistry.min_turns');

        $blank = ['messages' => 0, 'chars' => 0, 'questions' => 0, 'emoji_messages' => 0, 'turns' => 0, 'hours' => array_fill(0, 24, 0)];
        $sides = ['one' => $blank, 'two' => $blank];
        $delays = ['one' => [], 'two' => []];

        $changes = 0;
        $previous = null;
        $previousAt = null;
        $firstSender = null;
        $firstAt = null;
        $resonantAt = null;
        $contact = false;

        foreach ($messages as $message) {
            $key = (int) $message->sender_id === $userOneId ? 'one' : 'two';
            $body = (string) $message->body;
            $at = $message->created_at;

            $sides[$key]['messages']++;
            $sides[$key]['chars'] += mb_strlen($body);
            // Latin, Arabic/Urdu and full-width question marks.
            $sides[$key]['questions'] += preg_match('/[?؟？]/u', $body) === 1 ? 1 : 0;
            $sides[$key]['emoji_messages'] += preg_match('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B50}\x{2B55}]/u', $body) === 1 ? 1 : 0;
            $sides[$key]['hours'][$at->copy()->utc()->hour]++;

            if ($previous !== $key) {
                $sides[$key]['turns']++;
                if ($previous !== null) {
                    $changes++;
                    $delays[$key][] = (float) $previousAt->diffInMinutes($at, true);
                }
            }

            $firstSender ??= (int) $message->sender_id;
            $firstAt ??= $at;
            $contact = $contact || (bool) array_intersect($message->safety_flags ?? [], self::CONTACT_FLAGS);

            $bothWrote = $sides['one']['messages'] > 0 && $sides['two']['messages'] > 0;
            $talked = min($sides['one']['messages'], $sides['two']['messages']) >= $minEach && $changes >= $minTurns;
            if ($resonantAt === null && $bothWrote && ($talked || $contact)) {
                $resonantAt = $at;
            }

            $previous = $key;
            $previousAt = $at;
        }

        foreach (['one', 'two'] as $key) {
            sort($delays[$key]);
            $sides[$key]['replies'] = count($delays[$key]);
            $sides[$key]['reply_minutes_median'] = $delays[$key] ? round($delays[$key][intdiv(count($delays[$key]), 2)], 1) : null;
        }

        return [
            'side_one' => $sides['one'],
            'side_two' => $sides['two'],
            'turns' => $changes,
            'first_sender_id' => $firstSender,
            'first_message_at' => $firstAt,
            'last_message_at' => $previousAt,
            'resonant_at' => $resonantAt,
            'contact_exchanged' => $contact,
        ];
    }

    /** Create or refresh the outcome row for a match from its conversation as it stands now. */
    public function record(MatchRecord $match): MatchOutcome
    {
        $outcome = MatchOutcome::firstOrNew([
            'user_one_id' => $match->user_one_id,
            'user_two_id' => $match->user_two_id,
            'matched_at' => $match->created_at,
        ]);

        $conversationId = $match->conversation?->id;
        // Soft-deleted messages still count: an unmatch trashes them a moment before the match goes.
        $messages = $conversationId
            ? Message::withTrashed()->where('conversation_id', $conversationId)->orderBy('id')
                ->get(['id', 'sender_id', 'body', 'created_at', 'safety_flags'])
            : [];

        $outcome->fill([...$this->summarise($messages, $match->user_one_id), 'match_id' => $match->id, 'computed_at' => now()]);
        $outcome->save();

        return $outcome;
    }

    /** Take a final snapshot because the match is about to be deleted. Safe to call twice. */
    public function close(MatchRecord $match, ?int $endedBy, string $reason): MatchOutcome
    {
        $outcome = $this->record($match);

        if ($outcome->ended_at === null) {
            $outcome->forceFill(['ended_at' => now(), 'ended_by' => $endedBy, 'ended_reason' => $reason])->save();
        }

        return $outcome;
    }

    /** Bring rows up to date for live matches whose conversation changed. Returns rows written. */
    public function sync(): int
    {
        $written = 0;

        MatchRecord::query()->with('conversation')->chunkById(200, function ($matches) use (&$written) {
            $outcomes = MatchOutcome::query()->whereIn('match_id', $matches->pluck('id'))->whereNull('ended_at')->get()
                ->keyBy(fn (MatchOutcome $o) => "{$o->user_one_id}:{$o->user_two_id}:{$o->matched_at}");

            foreach ($matches as $match) {
                $outcome = $outcomes->get("{$match->user_one_id}:{$match->user_two_id}:{$match->created_at}");
                $lastMessageAt = $match->conversation?->last_message_at;

                $stale = $outcome === null
                    || $outcome->computed_at === null
                    || ($lastMessageAt !== null && $lastMessageAt->gt($outcome->computed_at));

                if ($stale) {
                    $this->record($match);
                    $written++;
                }
            }
        });

        return $written;
    }

    /** Delete rows whose conversation ended longer ago than the retention period. */
    public function prune(): int
    {
        return MatchOutcome::query()
            ->whereNotNull('ended_at')
            ->where('ended_at', '<', now()->subDays((int) config('frinder.chemistry.retention_days')))
            ->delete();
    }

    /**
     * Was this a real conversation? True / false once that is settled, null while it is too
     * early to say or the row must not be learned from.
     *
     * @param  CarbonInterface|null  $asOf  judge using only what had happened by this moment (backtests)
     */
    public function label(MatchOutcome $outcome, ?CarbonInterface $asOf = null): ?bool
    {
        $asOf ??= now();

        if (! $outcome->complete || $outcome->matched_at->gt($asOf)) {
            return null;
        }

        $deadline = $outcome->matched_at->copy()->addDays((int) config('frinder.chemistry.horizon_days'));
        $ended = $outcome->ended_at !== null && $outcome->ended_at->lte($asOf);

        // Nothing is settled until the match has ended or had its full horizon. Counting the
        // chats that clicked early while still waiting on the rest would flatter recent matches.
        if (! $ended && $asOf->lt($deadline)) {
            return null;
        }

        // A report is a safety event and a deleted account just left: neither says anything about chemistry.
        if ($ended && in_array($outcome->ended_reason, [MatchOutcome::ENDED_REPORT, MatchOutcome::ENDED_ACCOUNT_DELETED], true)) {
            return null;
        }

        if ($ended && $outcome->ended_reason === MatchOutcome::ENDED_BLOCK) {
            return false;
        }

        return $outcome->resonant_at !== null && $outcome->resonant_at->lte($deadline) && $outcome->resonant_at->lte($asOf);
    }
}
