<?php

namespace App\Models;

use App\Services\ConversationOutcomes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A mutual like. Named MatchRecord because "match" is a reserved keyword in PHP 8.
 */
class MatchRecord extends Model
{
    protected $table = 'matches';

    protected $fillable = ['user_one_id', 'user_two_id'];

    protected static function booted(): void
    {
        // Deleting a match cascades to its conversation and messages. Whatever path got here,
        // make sure the numbers-only outcome was captured first (callers that know why the
        // match ended have already closed it with the real reason).
        static::deleting(fn (MatchRecord $match) => app(ConversationOutcomes::class)
            ->close($match, null, MatchOutcome::ENDED_UNKNOWN));
    }

    public function userOne(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_one_id');
    }

    public function userTwo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_two_id');
    }

    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class, 'match_id');
    }

    public function involves(int $userId): bool
    {
        return $this->user_one_id === $userId || $this->user_two_id === $userId;
    }

    public function otherUserId(int $userId): int
    {
        return $this->user_one_id === $userId ? $this->user_two_id : $this->user_one_id;
    }

    /** Create the pair in canonical order (plus its conversation), or return the existing match. */
    public static function between(int $a, int $b): self
    {
        $match = static::firstOrCreate([
            'user_one_id' => min($a, $b),
            'user_two_id' => max($a, $b),
        ]);

        $match->conversation()->firstOrCreate([]);

        return $match;
    }
}
