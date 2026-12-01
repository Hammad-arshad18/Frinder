<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Report extends Model
{
    public const REASONS = ['harassment', 'spam', 'fake_profile', 'nudity', 'underage', 'scam', 'other'];

    public const STATUS_OPEN = 'open';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_DISMISSED = 'dismissed';

    /** Distinct open reports that shadowban an account until a moderator reviews it. */
    public const SHADOWBAN_THRESHOLD = 3;

    protected $fillable = [
        'reporter_id', 'reported_id', 'photo_id', 'message_id', 'reason', 'details', 'evidence',
        'status', 'resolved_by', 'resolved_at',
    ];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime', 'evidence' => 'array'];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reported(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_id')->withTrashed();
    }

    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class)->withTrashed();
    }
}
