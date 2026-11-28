@extends('layouts.guest')
@section('title', 'Forgot password')
@section('subtitle', 'We’ll email you a reset code')
@section('content')
<form method="POST" action="{{ route('password.email') }}" class="space-y-4">@csrf
    <div>
        <label class="block text-sm font-medium mb-1">Email</label>
        <input type="email" name="email" value="{{ old('email') }}" required class="w-full rounded-lg border-slate-300 border px-3 py-2">
    </div>
    <button class="w-full rounded-lg bg-indigo-600 text-white py-2 font-medium hover:bg-indigo-700">Send reset code</button>
    <p class="text-center text-sm text-slate-500"><a href="{{ route('login') }}" class="text-indigo-600">Back to sign in</a></p>
</form>
@endsection
