@extends('layouts.guest')
@section('title', 'Sign in')
@section('subtitle', 'Sign in to your account')
@section('content')
<form method="POST" action="{{ route('login') }}" class="space-y-4">@csrf
    <div>
        <label class="block text-sm font-medium mb-1">Email</label>
        <input type="email" name="email" value="{{ old('email') }}" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <div>
        <label class="block text-sm font-medium mb-1">Password</label>
        <input type="password" name="password" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <div class="flex items-center justify-between text-sm">
        <label class="flex items-center gap-2"><input type="checkbox" name="remember"> Remember me</label>
        <a href="{{ route('password.forgot') }}" class="text-indigo-600">Forgot password?</a>
    </div>
    <button class="w-full rounded-lg bg-indigo-600 text-white py-2 font-medium hover:bg-indigo-700">Sign in</button>
    <p class="text-center text-sm text-slate-500">No account? <a href="{{ route('register') }}" class="text-indigo-600">Create one</a></p>
</form>
@endsection
