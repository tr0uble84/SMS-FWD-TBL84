@extends('layouts.guest')
@section('title', 'Create account')
@section('subtitle', 'Create your account to forward your own SMS')
@section('content')
<form method="POST" action="{{ route('register') }}" class="space-y-4">@csrf
    <div>
        <label class="block text-sm font-medium mb-1">Name</label>
        <input name="name" value="{{ old('name') }}" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <div>
        <label class="block text-sm font-medium mb-1">Email</label>
        <input type="email" name="email" value="{{ old('email') }}" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <div>
        <label class="block text-sm font-medium mb-1">Password</label>
        <input type="password" name="password" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <div>
        <label class="block text-sm font-medium mb-1">Confirm password</label>
        <input type="password" name="password_confirmation" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <button class="w-full rounded-lg bg-indigo-600 text-white py-2 font-medium hover:bg-indigo-700">Create account</button>
    <p class="text-center text-sm text-slate-500">Already have an account? <a href="{{ route('login') }}" class="text-indigo-600">Sign in</a></p>
</form>
@endsection
