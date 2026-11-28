<?php

namespace App\Services;

use App\Mail\CodeMail;
use App\Models\User;
use App\Models\VerificationCode;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class VerificationService
{
    /**
     * Generate a fresh 6-digit code for a purpose, store it hashed, email it.
     * Any outstanding codes for the same purpose are invalidated first.
     */
    public function issue(User $user, string $purpose): void
    {
        VerificationCode::where('user_id', $user->id)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $ttl = (int) config('auth.code_ttl', 15);

        VerificationCode::create([
            'user_id' => $user->id,
            'purpose' => $purpose,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes($ttl),
        ]);

        Mail::to($user->email)->send(new CodeMail($code, $purpose, $ttl));
    }

    /**
     * Verify a submitted code. Returns true and consumes it on success.
     */
    public function verify(User $user, string $purpose, string $code): bool
    {
        $record = VerificationCode::where('user_id', $user->id)
            ->where('purpose', $purpose)
            ->whereNull('consumed_at')
            ->latest()
            ->first();

        if (! $record || ! $record->isUsable()) {
            return false;
        }

        if (! Hash::check($code, $record->code_hash)) {
            $record->increment('attempts');

            return false;
        }

        $record->update(['consumed_at' => now()]);

        return true;
    }
}
