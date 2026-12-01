<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class Photo extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const MAX_PER_USER = 6;

    public const SIZES = ['thumb', 'medium', 'full'];

    protected $fillable = [
        'user_id', 'url', 'position', 'disk', 'path', 'medium_path', 'thumb_path',
        'width', 'height', 'placeholder_color', 'status', 'rejection_reason', 'dhash',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isUploaded(): bool
    {
        return $this->path !== null;
    }

    public function pathFor(string $size): ?string
    {
        return match ($size) {
            'thumb' => $this->thumb_path ?? $this->path,
            'medium' => $this->medium_path ?? $this->path,
            default => $this->path,
        };
    }

    /**
     * Uploaded photos are served through a signed route so links can't be hotlinked forever.
     * The expiry is rounded to the next day boundary + 1 day so the URL is stable (cacheable) for a day.
     */
    public function urlFor(string $size = 'full'): ?string
    {
        if (! $this->isUploaded()) {
            return $this->url;
        }

        return URL::temporarySignedRoute(
            'media.photo',
            now()->utc()->startOfDay()->addDays(2),
            ['photo' => $this->id, 'size' => $size],
        );
    }

    public function deleteFiles(): void
    {
        if (! $this->isUploaded()) {
            return;
        }

        Storage::disk($this->disk)->delete(array_filter([$this->path, $this->medium_path, $this->thumb_path]));
    }

    protected static function booted(): void
    {
        static::deleting(fn (Photo $photo) => $photo->deleteFiles());
    }
}
