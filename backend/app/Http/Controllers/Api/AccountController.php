<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    /** DELETE /account — requires the password; data is purged after the grace window. */
    public function destroy(Request $request): Response
    {
        $data = $request->validate(['password' => ['required', 'string']]);
        $user = $request->user();

        if (! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => ['That password is not correct.']]);
        }

        $this->accounts->delete($user);

        return response()->noContent();
    }

    /** GET /account/export — everything we hold about the user (GDPR art. 15 / CCPA). */
    public function export(Request $request): JsonResponse
    {
        return response()->json($this->accounts->export($request->user()))
            ->header('Content-Disposition', 'attachment; filename="frinder-export.json"');
    }
}
