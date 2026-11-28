@extends('layouts.app')
@section('title', 'Admin — Users')
@section('content')
<div class="flex items-center justify-between mb-4">
    <h1 class="text-xl font-semibold">User management</h1>
    <form method="GET" action="{{ route('admin.users') }}">
        <input name="q" value="{{ $q }}" placeholder="Search name or email"
               class="rounded-lg border border-slate-300 px-3 py-2 text-sm w-64">
    </form>
</div>

<p class="text-xs text-slate-500 mb-4">Account administration only. Admins can suspend, reactivate, and grant admin — but cannot read any user's forwarded messages or channel credentials.</p>

<div class="bg-white rounded-2xl shadow-sm overflow-hidden">
    <table class="w-full text-sm">
        <thead class="bg-slate-50 text-slate-500 text-left"><tr>
            <th class="px-4 py-2">User</th><th class="px-4 py-2">Devices</th>
            <th class="px-4 py-2">Channels</th><th class="px-4 py-2">Role</th>
            <th class="px-4 py-2">Status</th><th class="px-4 py-2">Actions</th>
        </tr></thead>
        <tbody>
        @forelse ($users as $u)
            <tr class="border-t border-slate-100">
                <td class="px-4 py-2">
                    <div class="font-medium">{{ $u->name }}</div>
                    <div class="text-slate-400 text-xs">{{ $u->email }}</div>
                </td>
                <td class="px-4 py-2">{{ $u->devices_count }}</td>
                <td class="px-4 py-2">{{ $u->channels_count }}</td>
                <td class="px-4 py-2">
                    <span class="text-xs px-2 py-0.5 rounded {{ $u->role === 'admin' ? 'bg-indigo-100 text-indigo-700' : 'bg-slate-100 text-slate-600' }}">{{ $u->role }}</span>
                </td>
                <td class="px-4 py-2">
                    <span class="text-xs {{ $u->status === 'active' ? 'text-emerald-600' : 'text-rose-600' }}">{{ $u->status }}</span>
                </td>
                <td class="px-4 py-2">
                    <div class="flex gap-2">
                        <form method="POST" action="{{ route('admin.users.update', $u) }}">@csrf @method('PUT')
                            <input type="hidden" name="status" value="{{ $u->status === 'active' ? 'suspended' : 'active' }}">
                            <button class="text-xs {{ $u->status === 'active' ? 'text-rose-600' : 'text-emerald-600' }} hover:underline">
                                {{ $u->status === 'active' ? 'Suspend' : 'Activate' }}
                            </button>
                        </form>
                        <form method="POST" action="{{ route('admin.users.update', $u) }}">@csrf @method('PUT')
                            <input type="hidden" name="role" value="{{ $u->role === 'admin' ? 'user' : 'admin' }}">
                            <button class="text-xs text-indigo-600 hover:underline">
                                {{ $u->role === 'admin' ? 'Revoke admin' : 'Make admin' }}
                            </button>
                        </form>
                    </div>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="px-4 py-6 text-center text-slate-400">No users found.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<div class="mt-4">{{ $users->links() }}</div>
@endsection
