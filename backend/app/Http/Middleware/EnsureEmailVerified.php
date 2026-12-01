<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureEmailVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() && ! $request->user()->hasVerifiedEmail()) {
            return response()->json([
                'message' => 'Verify your email address to continue.',
                'code' => 'email_unverified',
            ], 403);
        }

        return $next($request);
    }
}
