<?php

namespace App\Providers;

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
        $tooMany = fn (string $message) => fn () => response()->json(['message' => $message], 429);

        // Auth: keyed by email + IP so one attacker can't lock out a victim from everywhere,
        // plus a looser per-IP ceiling against credential stuffing.
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by(strtolower((string) $request->input('email')).'|'.$request->ip())
                ->response($tooMany('Too many login attempts. Wait a minute and try again.')),
            Limit::perMinute(30)->by('login-ip:'.$request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('password', fn (Request $request) => [
            Limit::perMinute(3)->by(strtolower((string) $request->input('email')).'|'.$request->ip()),
            Limit::perHour(20)->by('pw-ip:'.$request->ip()),
        ]);

        RateLimiter::for('swipes', fn (Request $request) => Limit::perDay(config('frinder.limits.swipes_per_day'))
            ->by($byUser($request))
            ->response($tooMany('You have reached today\'s swipe limit. Come back tomorrow!')));

        RateLimiter::for('photos', fn (Request $request) => Limit::perDay(config('frinder.photos.per_day'))
            ->by($byUser($request))
            ->response($tooMany('Photo upload limit reached for today.')));

        RateLimiter::for('reports', fn (Request $request) => Limit::perDay(config('frinder.limits.reports_per_day'))
            ->by($byUser($request)));

        RateLimiter::for('messages', fn (Request $request) => Limit::perMinute(config('frinder.limits.messages_per_minute'))
            ->by($byUser($request))
            ->response($tooMany('You\'re sending messages too quickly. Slow down a little.')));
    }
}
