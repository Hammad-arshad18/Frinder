<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Per-user, per-UTC-day counters for the free daily allowances (super-likes, rewinds). */
class UsageCounter extends Model
{
    protected $fillable = ['user_id', 'key', 'day', 'count'];

    protected function casts(): array
    {
        return ['day' => 'date', 'count' => 'integer'];
    }

    public static function used(User $user, string $key): int
    {
        return (int) static::query()
            ->where('user_id', $user->id)
            ->where('key', $key)
            ->whereDate('day', now()->utc()->toDateString())
            ->value('count');
    }

    public static function bump(User $user, string $key): void
    {
        $counter = static::query()->firstOrCreate(
            ['user_id' => $user->id, 'key' => $key, 'day' => now()->utc()->toDateString()],
            ['count' => 0],
        );

        $counter->increment('count');
    }
}
