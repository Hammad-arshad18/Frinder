<?php

use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\TouchLastActive;
use App\Support\Wait;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['auth:sanctum']],
    )
    ->withMiddleware(function (Middleware $middleware) {
        // API clients get a 401 JSON instead of a redirect to a login page that doesn't exist.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');

        $middleware->api(append: [SecurityHeaders::class]);

        $middleware->alias([
            'active' => EnsureAccountActive::class,
            'admin' => EnsureAdmin::class,
            'verified.email' => EnsureEmailVerified::class,
            'touch' => TouchLastActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The app always gets JSON from /api — including 404s and 500s.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson()
        );

        // Plain `throttle:n,m` routes: say how long to wait instead of a bare "Too Many Attempts."
        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $seconds = (int) ($e->getHeaders()['Retry-After'] ?? 0);

            return response()->json([
                'message' => 'You\'re going a little fast. Try again in '.Wait::human($seconds).'.',
                'retry_after' => $seconds,
            ], 429, $e->getHeaders());
        });
    })->create();
