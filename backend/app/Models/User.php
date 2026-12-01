<?php

namespace App\Models;

use App\Notifications\ResetPasswordCode;
use App\Notifications\VerifyEmailCode;
use Carbon\Carbon;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    public const GENDERS = ['male', 'female', 'non_binary', 'other'];

    public const PREFERENCES = ['male', 'female', 'everyone'];

    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_BANNED = 'banned';

    /** Visible to nobody else, but the user isn't told (used for report pile-ups). */
    public const STATUS_SHADOWBANNED = 'shadowbanned';

    /** TrustService risk score at which a profile stops being shown to strangers. */
    public const RISK_HIDDEN = 50;

    public const RELATIONSHIP_GOALS = [
        'long_term',
        'long_term_open',
        'short_term_open',
        'short_term',
        'friends',
        'figuring_out',
    ];

    public const HEIGHT_MIN_CM = 120;

    public const HEIGHT_MAX_CM = 230;

    public const MAX_INTERESTS = 10;

    public const MAX_PROMPTS = 3;

    public const DEFAULT_NOTIFICATION_PREFS = [
        'matches' => true,
        'messages' => true,
        'quiet_hours_start' => null, // 0-23, local time
        'quiet_hours_end' => null,
        // Off: pushes say "New message" without the sender's name or the text.
        'previews' => true,
    ];

    /** Optional deck filters. Empty / null / false means "don't filter on this". */
    public const DEFAULT_DISCOVERY_FILTERS = [
        'goals' => [],
        'height_min' => null,
        'height_max' => null,
        'interests' => [],
        'active_recently' => false,
        'has_bio' => false,
        'min_photos' => 0,
    ];

    public const MAX_FILTER_INTERESTS = 5;

    public const MAX_FILTER_PHOTOS = 3;

    /** "Recently active" in the deck filter means seen within this many days. */
    public const ACTIVE_RECENTLY_DAYS = 7;

    public const DEFAULT_PRIVACY_PREFS = [
        'hide_distance' => false,
        'hide_age' => false,
        'hide_activity' => false,
        // Reciprocal: turn it off and you don't see other people's "Seen" either.
        'read_receipts' => true,
    ];

    /** Mirror the column defaults so freshly created models behave before a refresh. */
    protected $attributes = [
        'account_status' => self::STATUS_ACTIVE,
        'is_admin' => false,
        'locale' => 'en',
        'max_distance_km' => 80,
        'age_min' => 18,
        'age_max' => 60,
        'risk_score' => 0,
        'incognito' => false,
    ];

    protected $fillable = [
        'name',
        'email',
        'password',
        'birthdate',
        'gender',
        'interested_in',
        'bio',
        'city',
        'job_title',
        'photo_url',
        'last_active_at',
        'locale',
        'timezone',
        'max_distance_km',
        'age_min',
        'age_max',
        'interests',
        'prompts',
        'notification_prefs',
        'relationship_goal',
        'height_cm',
    ];

    protected $hidden = [
        'risk_reasons',
        'password',
        'remember_token',
        'email_verification_code',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_verification_expires_at' => 'datetime',
            'password' => 'hashed',
            'birthdate' => 'date',
            'last_active_at' => 'datetime',
            'last_login_at' => 'datetime',
            'location_updated_at' => 'datetime',
            'latitude' => 'float',
            'longitude' => 'float',
            'max_distance_km' => 'integer',
            'age_min' => 'integer',
            'age_max' => 'integer',
            'interests' => 'array',
            'prompts' => 'array',
            'notification_prefs' => 'array',
            'is_admin' => 'boolean',
            'height_cm' => 'integer',
            'paused_at' => 'datetime',
            'discovery_filters' => 'array',
            'privacy_prefs' => 'array',
            'incognito' => 'boolean',
            'password_changed_at' => 'datetime',
            'risk_score' => 'integer',
            'risk_reasons' => 'array',
            'risk_checked_at' => 'datetime',
        ];
    }

    // ---------------------------------------------------------------- relations

    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class)->orderBy('position')->orderBy('id');
    }

    /** Photos other people may see. */
    public function approvedPhotos(): HasMany
    {
        return $this->photos()->where('status', Photo::STATUS_APPROVED);
    }

    public function swipesGiven(): HasMany
    {
        return $this->hasMany(Swipe::class, 'swiper_id');
    }

    public function swipesReceived(): HasMany
    {
        return $this->hasMany(Swipe::class, 'swiped_id');
    }

    public function matchesAsOne(): HasMany
    {
        return $this->hasMany(MatchRecord::class, 'user_one_id');
    }

    public function matchesAsTwo(): HasMany
    {
        return $this->hasMany(MatchRecord::class, 'user_two_id');
    }

    public function blocksGiven(): HasMany
    {
        return $this->hasMany(Block::class, 'blocker_id');
    }

    public function pushTokens(): HasMany
    {
        return $this->hasMany(PushToken::class);
    }

    public function consents(): HasMany
    {
        return $this->hasMany(Consent::class);
    }

    public function reportsFiled(): HasMany
    {
        return $this->hasMany(Report::class, 'reporter_id');
    }

    public function signal(): HasOne
    {
        return $this->hasOne(UserSignal::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    // ---------------------------------------------------------------- helpers

    /** The other user in a match record. */
    public function otherUser(MatchRecord $match): ?self
    {
        return $match->user_one_id === $this->id ? $match->userTwo : $match->userOne;
    }

    /** Matches where this user is either side of the pair. */
    public function matches(): Builder
    {
        return MatchRecord::query()->where(fn ($q) => $q
            ->where('user_one_id', $this->id)
            ->orWhere('user_two_id', $this->id));
    }

    /**
     * Everyone this user must never see or be seen by: blocks in both directions.
     *
     * @return Collection<int, int>
     */
    public function blockedUserIds(): Collection
    {
        return Block::query()
            ->where('blocker_id', $this->id)
            ->pluck('blocked_id')
            ->merge(Block::query()->where('blocked_id', $this->id)->pluck('blocker_id'))
            ->unique()
            ->values();
    }

    public function hasBlockBetween(int $otherId): bool
    {
        return Block::query()
            ->where(fn ($q) => $q->where('blocker_id', $this->id)->where('blocked_id', $otherId))
            ->orWhere(fn ($q) => $q->where('blocker_id', $otherId)->where('blocked_id', $this->id))
            ->exists();
    }

    public function isActive(): bool
    {
        return in_array($this->account_status, [self::STATUS_ACTIVE, self::STATUS_SHADOWBANNED], true);
    }

    /** Only active accounts appear to other people. */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('account_status', self::STATUS_ACTIVE);
    }

    /**
     * People who may be shown to strangers (discovery deck, likes list): visible, verified, not
     * paused and not risk-limited. Paused people keep their matches and chats, so those lists
     * only use visible().
     */
    public function scopeDiscoverable(Builder $query): Builder
    {
        return $query->visible()
            ->whereNotNull('users.email_verified_at')
            ->whereNull('users.paused_at')
            ->where('users.risk_score', '<', self::RISK_HIDDEN);
    }

    public function isPaused(): bool
    {
        return $this->paused_at !== null;
    }

    /** @return array<string, mixed> */
    public function notificationPreferences(): array
    {
        return array_merge(self::DEFAULT_NOTIFICATION_PREFS, $this->notification_prefs ?? []);
    }

    /** @return array<string, mixed> */
    public function discoveryFilters(): array
    {
        return array_merge(self::DEFAULT_DISCOVERY_FILTERS, $this->discovery_filters ?? []);
    }

    /** @return array<string, bool> */
    public function privacyPreferences(): array
    {
        return array_merge(self::DEFAULT_PRIVACY_PREFS, $this->privacy_prefs ?? []);
    }

    public function sharesReadReceipts(): bool
    {
        return (bool) $this->privacyPreferences()['read_receipts'];
    }

    /** Has this user liked or super-liked `$otherId`? */
    public function hasLiked(int $otherId): bool
    {
        return Swipe::query()
            ->where('swiper_id', $this->id)
            ->where('swiped_id', $otherId)
            ->whereIn('type', Swipe::POSITIVE)
            ->exists();
    }

    public function isMatchedWith(int $otherId): bool
    {
        return MatchRecord::query()
            ->where('user_one_id', min($this->id, $otherId))
            ->where('user_two_id', max($this->id, $otherId))
            ->exists();
    }

    /**
     * May `$viewer` open this profile? Matches always can. Everyone else only if the profile could
     * legitimately reach them: active, verified, not paused, not risk-limited, no block either way,
     * and (when incognito) only after this user liked them. Stops profiles being read by walking ids.
     */
    public function canBeViewedBy(self $viewer): bool
    {
        if ($viewer->id === $this->id) {
            return true;
        }

        if ($this->account_status !== self::STATUS_ACTIVE || $viewer->hasBlockBetween($this->id)) {
            return false;
        }

        if ($this->isMatchedWith($viewer->id)) {
            return true;
        }

        if (! $this->hasVerifiedEmail() || $this->isPaused() || $this->risk_score >= self::RISK_HIDDEN) {
            return false;
        }

        return ! $this->incognito || $this->hasLiked($viewer->id);
    }

    /** True while the user's local clock is inside their quiet hours. */
    public function inQuietHours(?\DateTimeInterface $at = null): bool
    {
        $prefs = $this->notificationPreferences();
        $start = $prefs['quiet_hours_start'];
        $end = $prefs['quiet_hours_end'];

        if ($start === null || $end === null || $start === $end) {
            return false;
        }

        $hour = (int) Carbon::instance($at ?? now())
            ->setTimezone($this->timezone ?: 'UTC')
            ->format('G');

        return $start < $end
            ? $hour >= $start && $hour < $end
            : $hour >= $start || $hour < $end; // wraps past midnight
    }

    /** Distance in km to another user, rounded so exact positions can't be triangulated. */
    public function distanceTo(self $other): ?int
    {
        if ($this->latitude === null || $other->latitude === null) {
            return null;
        }

        $km = self::haversine($this->latitude, $this->longitude, $other->latitude, $other->longitude);

        return max(1, (int) round($km));
    }

    public static function haversine(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    // ---------------------------------------------------------------- email verification

    /** Wrong tries a single emailed code survives before it has to be replaced. */
    public const EMAIL_CODE_TRIES = 10;

    public const EMAIL_CODE_MINUTES = 30;

    /** A second request within this many seconds of a send is answered without another email. */
    public const EMAIL_CODE_RESEND_GAP = 20;

    /** Code emails one account can be sent per hour, so nobody's inbox can be flooded. */
    public const EMAIL_CODE_SENDS_PER_HOUR = 20;

    /**
     * The code to email. While a code is still good, asking again returns the SAME code and
     * extends it: emails can arrive late and out of order, and every one of them has to work.
     * A new code is only made when there is none, it expired, or it was guessed wrong too often.
     */
    public function issueEmailVerificationCode(): string
    {
        $code = $this->currentEmailVerificationCode();

        if ($code === null) {
            $code = (string) random_int(100000, 999999);
            // A fresh code starts with a full set of tries.
            RateLimiter::clear($this->emailCodeTriesKey());
        }

        $this->forceFill([
            // Encrypted rather than hashed, so the same code can be sent again.
            'email_verification_code' => Crypt::encryptString($code),
            'email_verification_expires_at' => now()->addMinutes(self::EMAIL_CODE_MINUTES),
        ])->save();

        return $code;
    }

    /** The code that would be accepted right now, if there is one that can be read back. */
    private function currentEmailVerificationCode(): ?string
    {
        if (! $this->email_verification_code
            || ! $this->email_verification_expires_at
            || $this->email_verification_expires_at->isPast()
            || $this->emailCodeIsLocked()) {
            return null;
        }

        try {
            return Crypt::decryptString($this->email_verification_code);
        } catch (DecryptException) {
            // A code from before codes were stored encrypted: it can be checked but not re-sent.
            return null;
        }
    }

    private function emailCodeMatches(string $code): bool
    {
        try {
            return hash_equals(Crypt::decryptString($this->email_verification_code), $code);
        } catch (DecryptException) {
            return Hash::check($code, $this->email_verification_code);
        }
    }

    /** True once the current code has been guessed wrong too often; only a new code clears it. */
    public function emailCodeIsLocked(): bool
    {
        return RateLimiter::tooManyAttempts($this->emailCodeTriesKey(), self::EMAIL_CODE_TRIES);
    }

    private function emailCodeTriesKey(): string
    {
        return 'email-code-tries:'.$this->id;
    }

    /**
     * Take the right to send a code email now. False means one went out a few seconds ago
     * (a double tap, or a retry while the first is still travelling), so another would only
     * be a duplicate. Atomic, so three taps at once still send one email.
     */
    public function claimEmailCodeSend(): bool
    {
        return Cache::add($this->emailCodeGapKey(), true, self::EMAIL_CODE_RESEND_GAP);
    }

    public function releaseEmailCodeSend(): void
    {
        Cache::forget($this->emailCodeGapKey());
    }

    /** Seconds until another code email may be sent, or 0 when one may go out now. */
    public function emailCodeSendsAvailableIn(): int
    {
        return RateLimiter::tooManyAttempts($this->emailCodeSendsKey(), self::EMAIL_CODE_SENDS_PER_HOUR)
            ? max(1, RateLimiter::availableIn($this->emailCodeSendsKey()))
            : 0;
    }

    private function emailCodeGapKey(): string
    {
        return 'email-code-sent:'.$this->id;
    }

    private function emailCodeSendsKey(): string
    {
        return 'email-code-sends:'.$this->id;
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailCode($this->issueEmailVerificationCode()));

        // Counted only once the email really went out.
        Cache::put($this->emailCodeGapKey(), true, self::EMAIL_CODE_RESEND_GAP);
        RateLimiter::hit($this->emailCodeSendsKey(), 3600);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordCode($token));
    }

    public function verifyEmailCode(string $code): bool
    {
        // Six digits can be guessed by brute force, so a code is only good for a few tries.
        if ($this->emailCodeIsLocked()) {
            return false;
        }

        if (! $this->email_verification_code
            || ! $this->email_verification_expires_at
            || $this->email_verification_expires_at->isPast()
            || ! $this->emailCodeMatches($code)) {
            RateLimiter::hit($this->emailCodeTriesKey(), self::EMAIL_CODE_MINUTES * 60);

            return false;
        }

        $this->forceFill([
            'email_verified_at' => now(),
            'email_verification_code' => null,
            'email_verification_expires_at' => null,
        ])->save();

        RateLimiter::clear($this->emailCodeTriesKey());

        return true;
    }

    /** Route Expo push notifications to every registered device. */
    public function routeNotificationForExpo(): array
    {
        return $this->pushTokens()->pluck('token')->all();
    }

    // ---------------------------------------------------------------- attributes

    protected function age(): Attribute
    {
        return Attribute::get(fn () => $this->birthdate?->age);
    }

    /** First approved photo wins; the legacy photo_url column is the fallback. */
    protected function primaryPhoto(): Attribute
    {
        return Attribute::get(function () {
            $photos = $this->relationLoaded('photos') ? $this->photos : $this->approvedPhotos()->get();
            $first = $photos->firstWhere('status', Photo::STATUS_APPROVED);

            return $first?->urlFor('medium') ?? $this->photo_url;
        });
    }

    /** 0–100: how filled-in the profile is. Used by ranking and the profile screen. */
    protected function profileCompleteness(): Attribute
    {
        return Attribute::get(function () {
            $photos = $this->relationLoaded('photos') ? $this->photos->count() : $this->photos()->count();

            $checks = [
                $photos >= 1,
                $photos >= 3,
                filled($this->bio),
                filled($this->city),
                filled($this->job_title),
                count($this->interests ?? []) >= 3,
                count($this->prompts ?? []) >= 1,
                $this->latitude !== null,
                filled($this->relationship_goal),
                $this->height_cm !== null,
            ];

            return (int) round(count(array_filter($checks)) / count($checks) * 100);
        });
    }
}
