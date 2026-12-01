<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * How one match's conversation went, in numbers only. Written by ConversationOutcomes and kept
 * after an unmatch or block removes the conversation itself; never holds message text.
 */
class MatchOutcome extends Model
{
    public const ENDED_UNMATCH = 'unmatch';

    public const ENDED_BLOCK = 'block';

    public const ENDED_REPORT = 'report';

    public const ENDED_ACCOUNT_DELETED = 'account_deleted';

    public const ENDED_UNKNOWN = 'unknown';

    /** Mirror the column defaults so a row that was just created reads the same as a fetched one. */
    protected $attributes = ['complete' => true, 'turns' => 0, 'contact_exchanged' => false];

    protected $fillable = [
        'match_id', 'user_one_id', 'user_two_id', 'matched_at', 'first_sender_id', 'first_message_at',
        'last_message_at', 'resonant_at', 'side_one', 'side_two', 'turns', 'contact_exchanged',
        'ended_at', 'ended_by', 'ended_reason', 'complete', 'computed_at',
    ];

    protected function casts(): array
    {
        return [
            'matched_at' => 'datetime',
            'first_message_at' => 'datetime',
            'last_message_at' => 'datetime',
            'resonant_at' => 'datetime',
            'side_one' => 'array',
            'side_two' => 'array',
            'turns' => 'integer',
            'contact_exchanged' => 'boolean',
            'ended_at' => 'datetime',
            'complete' => 'boolean',
            'computed_at' => 'datetime',
        ];
    }

    /** One person's half of the conversation (messages, chars, questions…), or null before any sync. */
    public function sideFor(int $userId): ?array
    {
        return $this->user_one_id === $userId ? $this->side_one : $this->side_two;
    }

    public function otherUserId(int $userId): int
    {
        return $this->user_one_id === $userId ? $this->user_two_id : $this->user_one_id;
    }
}
