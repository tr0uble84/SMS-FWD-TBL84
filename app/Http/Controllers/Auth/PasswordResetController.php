<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\VerificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

class PasswordResetController extends Controller
{
    public function __construct(private VerificationService $codes) {}

    public function showForgot()
    {
        return view('auth.forgot');
    }

    public function sendCode(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email']]);

        $user = User::where('email', $data['email'])->first();
        if ($user) {
            $this->codes->issue($user, 'reset');
        }

        return redirect()->route('password.reset.show', ['email' => $data['email']])
            ->with('status', 'If that account exists, a reset code is on its way.');
    }

    public function showReset(Request $request)
    {
        return view('auth.reset', ['email' => $request->query('email')]);
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! $this->codes->verify($user, 'reset', $data['code'])) {
            return back()->withErrors(['code' => 'Invalid or expired code.'])->withInput();
        }

        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        $user->tokens()->delete();

        return redirect()->route('login')->with('status', 'Password updated — please sign in.');
    }
}
