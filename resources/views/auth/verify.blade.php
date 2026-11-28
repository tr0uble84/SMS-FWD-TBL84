@extends('layouts.guest')
@section('title', 'Verify email')
@section('subtitle', 'Enter the 6-digit code we emailed you')
@section('content')
<form method="POST" action="{{ route('verify') }}" class="space-y-4">@csrf
    <input type="hidden" name="email" value="{{ $email }}">
    <div>
        <label class="block text-sm font-medium mb-1">Verification code</label>
        <input name="code" inputmode="numeric" autocomplete="one-time-code" required
               class="w-full rounded-lg border-slate-300 border px-3 py-2 tracking-[0.4em] text-center text-lg">
    </div>
    <button class="w-full rounded-lg bg-indigo-600 text-white py-2 font-medium hover:bg-indigo-700">Verify</button>
</form>
<form method="POST" action="{{ route('password.email') }}" class="mt-3 hidden"></form>
@endsection
