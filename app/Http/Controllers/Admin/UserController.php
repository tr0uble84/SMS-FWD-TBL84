<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Admin account administration only: list, search, suspend/activate, grant or
 * revoke admin. Admins do NOT get access to any user's forwarded messages or
 * channel credentials — those stay the user's own.
 */
class UserController extends Controller
{
    public function index(Request $request)
    {
        $q = $request->query('q');

        $users = User::query()
            ->when($q, fn ($query) => $query->where(function ($w) use ($q) {
                $w->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%");
            }))
            ->withCount(['devices', 'channels'])
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.users', ['users' => $users, 'q' => $q]);
    }

    public function update(Request $request, User $user)
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:active,suspended'],
            'role' => ['nullable', 'in:user,admin'],
        ]);

        // Guard: don't let an admin lock themselves out of admin.
        if (($data['role'] ?? $user->role) !== 'admin' && $user->id === $request->user()->id) {
            return back()->withErrors(['role' => 'You cannot remove your own admin role.']);
        }

        if (($data['status'] ?? null) === 'suspended' && $user->id === $request->user()->id) {
            return back()->withErrors(['status' => 'You cannot suspend your own account.']);
        }

        $user->update(array_filter([
            'status' => $data['status'] ?? null,
            'role' => $data['role'] ?? null,
        ]));

        // Suspending kills active device tokens immediately.
        if (($data['status'] ?? null) === 'suspended') {
            $user->tokens()->delete();
        }

        return back()->with('status', "Updated {$user->email}.");
    }
}
