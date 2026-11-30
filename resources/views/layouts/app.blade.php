<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Dashboard') — {{ config('app.name') }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="h-full bg-slate-100 text-slate-900">
<nav class="bg-white border-b border-slate-200">
    <div class="max-w-5xl mx-auto px-4 h-14 flex items-center justify-between">
        <div class="flex items-center gap-6">
            <a href="{{ route('dashboard') }}" class="font-bold">{{ config('app.name') }}</a>
            <a href="{{ route('dashboard') }}" class="text-sm text-slate-600 hover:text-slate-900">Dashboard</a>
            <a href="{{ route('inbox.index') }}" class="text-sm text-slate-600 hover:text-slate-900">Inbox</a>
            <a href="{{ route('channels.index') }}" class="text-sm text-slate-600 hover:text-slate-900">Channels</a>
            <a href="{{ route('rules.index') }}" class="text-sm text-slate-600 hover:text-slate-900">Rules</a>
            @auth
                @if (auth()->user()->isAdmin())
                    <a href="{{ route('admin.users') }}" class="text-sm text-indigo-600 hover:text-indigo-800">Admin</a>
                @endif
            @endauth
        </div>
        <div class="flex items-center gap-3">
            <span class="text-sm text-slate-500">{{ auth()->user()->email ?? '' }}</span>
            <form method="POST" action="{{ route('logout') }}">@csrf
                <button class="text-sm text-slate-600 hover:text-rose-600">Log out</button>
            </form>
        </div>
    </div>
</nav>

<main class="max-w-5xl mx-auto px-4 py-8">
    @if (session('status'))
        <div class="mb-4 rounded-lg bg-emerald-50 border border-emerald-200 px-4 py-3 text-sm text-emerald-800">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="mb-4 rounded-lg bg-rose-50 border border-rose-200 px-4 py-3 text-sm text-rose-800">
            <ul class="list-disc list-inside">
                @foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach
            </ul>
        </div>
    @endif

    @yield('content')
</main>
</body>
</html>
