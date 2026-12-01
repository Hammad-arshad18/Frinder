<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Services\AccountService;
use App\Support\Wait;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
            'birthdate' => ['required', 'date', 'before:-18 years', 'after:-100 years'],
            'gender' => ['required', Rule::in(User::GENDERS)],
            'interested_in' => ['required', Rule::in(User::PREFERENCES)],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'accept_terms' => ['accepted'],
            'confirm_age' => ['accepted'],
        ], [
            'birthdate.before' => 'You must be 18 or older to use Frinder.',
            'accept_terms.accepted' => 'Please accept the Terms and Privacy Policy.',
            'confirm_age.accepted' => 'Please confirm you are 18 or older.',
        ]);

        $user = DB::transaction(function () use ($data, $request) {
            $user = User::create([
                ...collect($data)->except(['accept_terms', 'confirm_age', 'device_name'])->all(),
                'email' => strtolower($data['email']),
                'last_active_at' => now(),
            ]);

            $this->accounts->recordConsents($user, $request->ip());

            return $user;
        });

        $user->forceFill(['last_login_at' => now()])->save();

        // The account exists now. If the mail server hiccups, still sign them in: the verify
        // screen can send the code again, whereas an error here would leave an email that is
        // "already taken" on the next try.
        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $e) {
            report($e);
        }

        $user->load('photos');

        return response()->json($this->session($user, $data['device_name'] ?? null), 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:60'],
        ]);

        $user = User::where('email', strtolower($data['email']))->first();

        if (! $user) {
            // Spend the same time as a real password check, so response time doesn't reveal
            // which emails have accounts.
            Hash::make($data['password']);
        }

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['These credentials do not match our records.'],
            ]);
        }

        if ($user->account_status === User::STATUS_BANNED) {
            throw ValidationException::withMessages([
                'email' => ['This account has been banned for breaking the community guidelines.'],
            ]);
        }

        $device = $this->deviceName($data['device_name'] ?? null);

        // A device this account hasn't been signed in on before: tell the owner by email.
        if ($user->last_login_at && ! $user->tokens()->where('name', $device)->exists()) {
            $user->notify(new SecurityAlert(SecurityAlert::NEW_LOGIN, $device));
        }

        $user->forceFill(['last_active_at' => now(), 'last_login_at' => now()])->save();
        $user->load('photos');

        return response()->json($this->session($user, $device));
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => new UserResource($request->user()->load('photos')),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }

    // ------------------------------------------------------------ email verification

    public function verifyEmail(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'digits:6']]);
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['user' => new UserResource($user->load('photos'))]);
        }

        if (! $user->verifyEmailCode($data['code'])) {
            throw ValidationException::withMessages([
                'code' => [$user->emailCodeIsLocked()
                    ? 'Too many wrong tries. Ask for the code again and use the one from the new email.'
                    : 'That code is not right. Check the email and try again.'],
            ]);
        }

        return response()->json(['user' => new UserResource($user->fresh()->load('photos'))]);
    }

    public function resendVerification(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['message' => 'Your email is already verified.']);
        }

        // Asked again within seconds (a double tap, or the first email is still on its way):
        // answer yes without a second email. Never an error, because nothing went wrong.
        // The exception is a code that was guessed wrong too often: every email so far is
        // dead, so the replacement goes out at once.
        if (! $user->claimEmailCodeSend() && ! $user->emailCodeIsLocked()) {
            return response()->json([
                'message' => 'We just sent your code. Emails can take a minute to arrive.',
                'sent' => false,
            ]);
        }

        if ($wait = $user->emailCodeSendsAvailableIn()) {
            $user->releaseEmailCodeSend();

            return response()->json([
                'message' => 'We have sent you a lot of codes. Use the one in the latest email, or ask again in '.Wait::human($wait).'.',
                'retry_after' => $wait,
            ], 429, ['Retry-After' => $wait]);
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $e) {
            report($e);
            $user->releaseEmailCodeSend();

            return response()->json([
                'message' => 'We couldn\'t send the email just now. Please try again in a moment.',
            ], 503);
        }

        return response()->json([
            'message' => 'Your code is on its way to '.$user->email.'. It can take a minute to arrive.',
            'sent' => true,
        ]);
    }

    // ------------------------------------------------------------ password reset

    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        try {
            Password::sendResetLink(['email' => strtolower($data['email'])]);
        } catch (Throwable $e) {
            // A mail failure only happens for real accounts, so answering differently would
            // reveal which emails are registered.
            report($e);
        }

        // Same answer whether or not the account exists, so emails can't be enumerated.
        return response()->json([
            'message' => 'If an account exists for that email, a reset link has been sent.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', PasswordRule::defaults()],
        ]);

        $status = Password::reset(
            ['email' => strtolower($data['email']), 'token' => $data['token'], 'password' => $data['password'], 'password_confirmation' => $request->input('password_confirmation')],
            function (User $user, string $password) {
                $user->forceFill(['password' => $password, 'password_changed_at' => now()])->save();
                // A reset signs out every device.
                $user->tokens()->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => [__($status)]]);
        }

        User::where('email', strtolower($data['email']))->first()
            ?->notify(new SecurityAlert(SecurityAlert::PASSWORD_CHANGED));

        return response()->json(['message' => 'Password updated. Log in with your new password.']);
    }

    /** The label shown in Settings → Security → Devices. */
    private function deviceName(?string $device): string
    {
        $device = trim(preg_replace('/[^\P{C}]+/u', '', (string) $device));

        return $device !== '' ? $device : 'Mobile device';
    }

    /** @return array<string, mixed> */
    private function session(User $user, ?string $device = null): array
    {
        $expiresAt = now()->addMinutes((int) config('frinder.accounts.token_ttl_minutes'));

        // Not authenticated yet on this request — tell the resource it is rendering the owner's view.
        request()->setUserResolver(fn () => $user);

        return [
            'token' => $user->createToken($this->deviceName($device), ['*'], $expiresAt)->plainTextToken,
            'expires_at' => $expiresAt->toIso8601String(),
            'must_verify_email' => ! $user->hasVerifiedEmail(),
            'user' => new UserResource($user),
        ];
    }
}
