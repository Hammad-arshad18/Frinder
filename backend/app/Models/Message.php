<?php

namespace App\Models;

use App\Services\ContentFilter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Message extends Model
{
    use SoftDeletes;

    public const MAX_LENGTH = 2000;

    /** The only reactions the app offers. Only the recipient of a message can react to it. */
    public const REACTIONS = ['❤️', '😂', '😮', '😢', '👍', '🔥'];

    protected $fillable = ['conversation_id', 'sender_id', 'body', 'client_id', 'read_at', 'flagged_at', 'reaction', 'safety_flags'];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'flagged_at' => 'datetime',
            'safety_flags' => 'array',
        ];
    }

    /** What the recipient is told about this message, if anything (see ContentFilter::noticeFor). */
    public function safetyNotice(): ?string
    {
        return ContentFilter::noticeFor($this->safety_flags ?? []);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
