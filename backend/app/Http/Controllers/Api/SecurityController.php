<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Notifications\SecurityAlert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/** Password changes and the list of devices signed in to the account. */
class SecurityController extends Controller
{
    /**
     * PUT /auth/password {current_password, password, password_confirmation}
     * Keeps this device signed in, signs out every other one and emails the owner.
     */
    public function changePassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'different:current_password', PasswordRule::defaults()],
        ], [
            'password.different' => 'Choose a password you haven\'t just used.',
        ]);

        $user = $request->user();

        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => ['That password is not correct.']]);
        }

        $user->forceFill(['password' => $data['password'], 'password_changed_at' => now()])->save();

        $signedOut = $this->otherTokens($request)->delete();
        $user->notify(new SecurityAlert(SecurityAlert::PASSWORD_CHANGED));

        return response()->json([
            'message' => 'Password updated.',
            'signed_out' => $signedOut,
            'password_changed_at' => $user->password_changed_at->toIso8601String(),
        ]);
    }

    /** GET /auth/sessions — every device signed in to this account, this one first. */
    public function sessions(Request $request): JsonResponse
    {
        $currentId = $this->currentTokenId($request);

        $sessions = $request->user()->tokens()
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->get()
            ->map(fn (PersonalAccessToken $token) => [
                'id' => $token->id,
                // Tokens issued before devices were named are all called "mobile".
                'device' => $token->name === 'mobile' ? 'Mobile device' : $token->name,
                'current' => $token->id === $currentId,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
            ])
            ->sortByDesc(fn (array $s) => [$s['current'], $s['last_used_at'] ?? $s['created_at']])
            ->values();

        return response()->json(['data' => $sessions]);
    }

    /** DELETE /auth/sessions/{id} — sign one device out. Only the owner's own tokens are reachable. */
    public function revoke(Request $request, int $id): Response
    {
        $deleted = $request->user()->tokens()->whereKey($id)->delete();
        abort_if($deleted === 0, 404);

        return response()->noContent();
    }

    /** POST /auth/sessions/revoke-others — sign out everywhere except this device. */
    public function revokeOthers(Request $request): JsonResponse
    {
        return response()->json(['signed_out' => $this->otherTokens($request)->delete()]);
    }

    private function otherTokens(Request $request)
    {
        $currentId = $this->currentTokenId($request);

        return $request->user()->tokens()->when($currentId, fn ($q) => $q->whereKeyNot($currentId));
    }

    private function currentTokenId(Request $request): ?int
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token->id : null;
    }
}
