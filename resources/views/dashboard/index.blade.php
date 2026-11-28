@extends('layouts.app')
@section('title', 'Dashboard')
@section('content')
<div class="bg-gradient-to-r from-indigo-600 to-violet-600 rounded-2xl p-6 mb-8 text-white flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
    <div>
        <h2 class="text-lg font-semibold">Get the Android app</h2>
        <p class="text-indigo-100 text-sm mt-1">Install it on your phone, sign in with this account, and it forwards your incoming SMS to the channels you set below.</p>
    </div>
    @if (config('app.apk_url'))
        <a href="{{ config('app.apk_url') }}" class="shrink-0 inline-flex items-center gap-2 bg-white text-indigo-700 font-medium rounded-lg px-5 py-2.5 hover:bg-indigo-50">
            Download APK{{ config('app.apk_version') ? ' ('.config('app.apk_version').')' : '' }}
        </a>
    @else
        <span class="shrink-0 inline-flex items-center gap-2 bg-white/20 text-white font-medium rounded-lg px-5 py-2.5">App coming soon</span>
    @endif
</div>

<div class="grid sm:grid-cols-3 gap-4 mb-8">
    <div class="bg-white rounded-2xl p-5 shadow-sm">
        <div class="text-3xl font-bold">{{ $devices->count() }}</div>
        <div class="text-sm text-slate-500">Devices</div>
    </div>
    <a href="{{ route('channels.index') }}" class="bg-white rounded-2xl p-5 shadow-sm hover:ring-2 ring-indigo-200">
        <div class="text-3xl font-bold">{{ $channelCount }}</div>
        <div class="text-sm text-slate-500">Forwarding channels</div>
    </a>
    <a href="{{ route('rules.index') }}" class="bg-white rounded-2xl p-5 shadow-sm hover:ring-2 ring-indigo-200">
        <div class="text-3xl font-bold">{{ $ruleCount }}</div>
        <div class="text-sm text-slate-500">Rules</div>
    </a>
</div>

<h2 class="font-semibold mb-3">Your devices</h2>
<div class="bg-white rounded-2xl shadow-sm overflow-hidden mb-8">
    <table class="w-full text-sm">
        <thead class="bg-slate-50 text-slate-500 text-left"><tr>
            <th class="px-4 py-2">Device</th><th class="px-4 py-2">App</th>
            <th class="px-4 py-2">Forwarding</th><th class="px-4 py-2">Last seen</th>
        </tr></thead>
        <tbody>
        @forelse ($devices as $device)
            <tr class="border-t border-slate-100">
                <td class="px-4 py-2">{{ $device->name ?: 'Device #'.$device->id }}</td>
                <td class="px-4 py-2 text-slate-500">{{ $device->app_version ?: '—' }}</td>
                <td class="px-4 py-2">{!! $device->forwarding_enabled ? '<span class="text-emerald-600">on</span>' : '<span class="text-rose-600">off</span>' !!}</td>
                <td class="px-4 py-2 text-slate-500">{{ optional($device->last_seen_at)->diffForHumans() ?? 'never' }}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="px-4 py-6 text-center text-slate-400">No devices yet — sign in from the app to register one.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>

<h2 class="font-semibold mb-3">Recent messages</h2>
<div class="bg-white rounded-2xl shadow-sm overflow-hidden">
    <table class="w-full text-sm">
        <thead class="bg-slate-50 text-slate-500 text-left"><tr>
            <th class="px-4 py-2">From</th><th class="px-4 py-2">Message</th>
            <th class="px-4 py-2">Status</th><th class="px-4 py-2">When</th>
        </tr></thead>
        <tbody>
        @forelse ($logs as $log)
            <tr class="border-t border-slate-100">
                <td class="px-4 py-2 whitespace-nowrap">{{ $log->sms_from ?: '—' }}</td>
                <td class="px-4 py-2 text-slate-600 max-w-xs truncate">{{ Str::limit($log->sms_body, 60) }}</td>
                <td class="px-4 py-2">{{ $log->status }}</td>
                <td class="px-4 py-2 text-slate-500 whitespace-nowrap">{{ $log->created_at->diffForHumans() }}</td>
            </tr>
        @empty
            <tr><td colspan="4" class="px-4 py-6 text-center text-slate-400">No forwarded messages yet.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
@endsection
