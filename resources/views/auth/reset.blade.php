@extends('layouts.guest')
@section('title', 'Reset password')
@section('subtitle', 'Enter the code and choose a new password')
@section('content')
<form method="POST" action="{{ route('password.reset') }}" class="space-y-4">@csrf
    <div>
        <label class="block text-sm font-medium mb-1">Email</label>
        <input type="email" name="email" value="{{ old('email', $email) }}" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <div>
        <label class="block text-sm font-medium mb-1">Reset code</label>
        <input name="code" inputmode="numeric" required class="w-full rounded-lg border-slate-300 border px-3 py-2 tracking-[0.3em] text-center">
    </div>
    <div>
        <label class="block text-sm font-medium mb-1">New password</label>
        <input type="password" name="password" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <div>
        <label class="block text-sm font-medium mb-1">Confirm new password</label>
        <input type="password" name="password_confirmation" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <button class="w-full rounded-lg bg-indigo-600 text-white py-2 font-medium hover:bg-indigo-700">Update password</button>
</form>
@endsection
