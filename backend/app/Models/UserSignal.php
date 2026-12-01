<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a person's own behaviour says about them: whose profiles they like (taste), how
 * choosy they are (like_rate) and how reliably they answer messages (reply_rate, reply_minutes).
 * Rebuilt by MatchSignals; never edited by hand. `style` (how they chat) is the exception: it is
 * written only by the nightly `frinder:chemistry` run, so deck scores don't shift between pages.
 */
class UserSignal extends Model
{
    public const UPDATED_AT = null;

    public const CREATED_AT = null;

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = ['user_id', 'taste', 'swipes_count', 'like_rate', 'reply_rate', 'reply_minutes', 'computed_at', 'style', 'style_computed_at'];

    protected function casts(): array
    {
        return [
            'taste' => 'array',
            'swipes_count' => 'integer',
            'like_rate' => 'float',
            'reply_rate' => 'float',
            'reply_minutes' => 'integer',
            'computed_at' => 'datetime',
            'style' => 'array',
            'style_computed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
