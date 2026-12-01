<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Append-only audit log of every moderation decision (human or automated). */
class ModerationAction extends Model
{
    protected $fillable = ['actor_id', 'target_user_id', 'action', 'reason', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public static function record(?User $actor, ?int $targetUserId, string $action, ?string $reason = null, array $meta = []): self
    {
        return static::create([
            'actor_id' => $actor?->id,
            'target_user_id' => $targetUserId,
            'action' => $action,
            'reason' => $reason,
            'meta' => $meta ?: null,
        ]);
    }
}
