<?php

namespace App\Providers;

use App\Support\Wait;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // BROADCAST_CONNECTION=ably with no ABLY_KEY yet: the Ably SDK throws as soon as it's built,
        // which would break every request and artisan command. Run without live updates instead
        // (the app notices via POST /realtime/token and polls).
        if (config('broadcasting.default') === 'ably' && blank(config('broadcasting.connections.ably.key'))) {
            config(['broadcasting.default' => 'null']);
        }
    }

    public function boot(): void
    {
        // Production also checks passwords against known breaches (HaveIBeenPwned k-anonymity API).
        Password::defaults(fn () => $this->app->isProduction()
            ? Password::min(8)->letters()->numbers()->uncompromised()
            : Password::min(8)->letters()->numbers());

        $this->configureRateLimits();
    }

    private function configureRateLimits(): void
    {
        $byUser = fn (Request $request) => $request->user()?->id ?: $request->ip();

        // Every 429 says how long to wait (":wait" in the message) and carries `retry_after`
        // in seconds, which the app turns into a countdown instead of a dead end.
        $tooMany = fn (string $message) => function (Request $request, array $headers) use ($message) {
            $seconds = (int) ($headers['Retry-After'] ?? 0);

            return response()->json([
                'message' => str_replace(':wait', Wait::human($seconds), $message),
                'retry_after' => $seconds,
            ], 429, $headers);
        };

        // Auth: keyed by email + IP so one attacker can't lock out a victim from everywhere,
        // plus a looser per-IP ceiling against credential stuffing.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(10)->by(strtolower((string) $request->input('email')).'|'.$request->ip())
                ->response($tooMany('Too many login attempts. Try again in :wait.')),
            Limit::perMinute(60)->by('login-ip:'.$request->ip())
                ->response($tooMany('Too many login attempts from this network. Try again in :wait.')),
        ]);

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)->by($request->ip())
            ->response($tooMany('Too many sign-ups from this network. Try again in :wait.')));

        // Asking for a reset email and submitting the new password are counted apart, so
        // requesting the email doesn't use up the tries for setting the password.
        RateLimiter::for('password-forgot', fn (Request $request) => [
            Limit::perMinute(3)->by('forgot:'.strtolower((string) $request->input('email')).'|'.$request->ip())
                ->response($tooMany('You just asked for a reset email. Try again in :wait.')),
            Limit::perHour(30)->by('forgot-ip:'.$request->ip())
                ->response($tooMany('Too many reset emails from this network. Try again in :wait.')),
        ]);

        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(10)
            ->by('reset:'.strtolower((string) $request->input('email')).'|'.$request->ip())
            ->response($tooMany('Too many tries. Try again in :wait.')));

        // Email code. Guessing is stopped by the per-code cap in User::verifyEmailCode (a code
        // dies after a few wrong tries), so this only has to stop a flood.
        RateLimiter::for('otp-verify', fn (Request $request) => Limit::perMinute(20)
            ->by('otp-verify:'.$byUser($request))
            ->response($tooMany('Too many tries. Try again in :wait.')));

        // The app makes people wait 30 seconds between codes; the hourly cap stops inbox flooding.
        RateLimiter::for('otp-resend', fn (Request $request) => [
            Limit::perMinute(3)->by('otp-resend-minute:'.$byUser($request))
                ->response($tooMany('We just sent you a code. You can ask for another in :wait.')),
            Limit::perHour(12)->by('otp-resend-hour:'.$byUser($request))
                ->response($tooMany('You have asked for a lot of codes. You can ask for another in :wait.')),
        ]);

        RateLimiter::for('swipes', fn (Request $request) => Limit::perDay(config('frinder.limits.swipes_per_day'))
            ->by($byUser($request))
            ->response($tooMany('You have reached today\'s swipe limit. Come back tomorrow!')));

        RateLimiter::for('photos', fn (Request $request) => Limit::perDay(config('frinder.photos.per_day'))
            ->by($byUser($request))
            ->response($tooMany('Photo upload limit reached for today.')));

        RateLimiter::for('reports', fn (Request $request) => Limit::perDay(config('frinder.limits.reports_per_day'))
            ->by($byUser($request))
            ->response($tooMany('You have sent a lot of reports today. Our team is on it; try again tomorrow.')));

        RateLimiter::for('messages', fn (Request $request) => Limit::perMinute(config('frinder.limits.messages_per_minute'))
            ->by($byUser($request))
            ->response($tooMany('You\'re sending messages too quickly. Slow down a little.')));
    }
}
