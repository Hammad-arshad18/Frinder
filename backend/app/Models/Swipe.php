<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Swipe extends Model
{
    public const LIKE = 'like';

    public const PASS = 'pass';

    public const SUPER_LIKE = 'super_like';

    public const TYPES = [self::LIKE, self::PASS, self::SUPER_LIKE];

    public const POSITIVE = [self::LIKE, self::SUPER_LIKE];

    /** Free daily allowances — never sold, reset at midnight UTC. */
    public const SUPER_LIKES_PER_DAY = 1;

    public const REWINDS_PER_DAY = 1;

    /** Only swipes newer than this can be rewound. */
    public const REWIND_WINDOW_HOURS = 24;

    protected $fillable = ['swiper_id', 'swiped_id', 'type'];

    public function swiper(): BelongsTo
    {
        return $this->belongsTo(User::class, 'swiper_id');
    }

    public function swiped(): BelongsTo
    {
        return $this->belongsTo(User::class, 'swiped_id');
    }
}
