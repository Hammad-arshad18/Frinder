<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Suspended / banned accounts can still read their own profile, export data and delete the account. */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->isActive()) {
            return response()->json([
                'message' => $user->account_status === User::STATUS_BANNED
                    ? 'This account has been banned for breaking the community guidelines.'
                    : 'This account is suspended while our team reviews it.',
                'code' => 'account_'.$user->account_status,
                'reason' => $user->status_reason,
            ], 403);
        }

        return $next($request);
    }
}
