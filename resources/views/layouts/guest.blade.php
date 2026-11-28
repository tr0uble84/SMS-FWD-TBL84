<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'Sign in') — {{ config('app.name') }}</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="h-full bg-slate-100 text-slate-900">
<div class="min-h-full flex flex-col justify-center py-12 px-4">
    <div class="mx-auto w-full max-w-md">
        <h1 class="text-center text-2xl font-bold mb-1">{{ config('app.name') }}</h1>
        <p class="text-center text-sm text-slate-500 mb-6">@yield('subtitle')</p>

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

        <div class="bg-white shadow-sm rounded-2xl p-6">
            @yield('content')
        </div>
    </div>
</div>
</body>
</html>
