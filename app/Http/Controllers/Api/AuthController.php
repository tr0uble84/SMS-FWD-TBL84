<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\User;
use App\Services\VerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private VerificationService $codes) {}

    /** Create an account and email a signup verification code. */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => $data['password'], // hashed via cast
        ]);

        $this->codes->issue($user, 'signup');

        return response()->json([
            'message' => 'Account created. Check your email for a verification code.',
        ], 201);
    }

    /** Verify the signup code and mark the email confirmed. */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! $this->codes->verify($user, 'signup', $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Invalid or expired code.']);
        }

        if (! $user->email_verified_at) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return response()->json(['message' => 'Email verified. You can now sign in.']);
    }

    /** Resend a verification or reset code. */
    public function resend(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'purpose' => ['required', 'in:signup,reset'],
        ]);

        $user = User::where('email', $data['email'])->first();
        // Do not reveal whether the account exists.
        if ($user) {
            $this->codes->issue($user, $data['purpose']);
        }

        return response()->json(['message' => 'If the account exists, a code has been sent.']);
    }

    /** Password + verified-email login; returns a device API token. */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:255'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['email' => 'These credentials do not match our records.']);
        }

        if (! $user->email_verified_at) {
            throw ValidationException::withMessages(['email' => 'Please verify your email first.']);
        }

        if (! $user->isActive()) {
            throw ValidationException::withMessages(['email' => 'This account is suspended.']);
        }

        $device = $user->devices()->create([
            'name' => $data['device_name'] ?? 'Mobile device',
            'platform' => 'android',
            'last_seen_at' => now(),
        ]);

        // Token ability is scoped to device operations only.
        $token = $user->createToken('device:'.$device->id, ['device'])->plainTextToken;

        return response()->json([
            'token' => $token,
            'device_id' => $device->id,
            'user' => ['id' => $user->id, 'name' => $user->name, 'email' => $user->email],
        ]);
    }

    /** Begin a password reset — emails a reset code. */
    public function forgotPassword(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        $user = User::where('email', $data['email'])->first();
        if ($user) {
            $this->codes->issue($user, 'reset');
        }

        return response()->json(['message' => 'If the account exists, a reset code has been sent.']);
    }

    /** Complete a password reset with the emailed code. */
    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! $this->codes->verify($user, 'reset', $data['code'])) {
            throw ValidationException::withMessages(['code' => 'Invalid or expired code.']);
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();

        // Invalidate existing device tokens after a password change.
        $user->tokens()->delete();

        return response()->json(['message' => 'Password updated. Please sign in again.']);
    }

    /** Revoke the current device token. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out.']);
    }
}
