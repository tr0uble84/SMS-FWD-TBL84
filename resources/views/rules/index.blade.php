@extends('layouts.app')
@section('title', 'Rules')
@section('content')
<div class="flex items-center justify-between mb-4">
    <h1 class="text-xl font-semibold">Forwarding rules</h1>
</div>
<p class="text-sm text-slate-500 mb-4">With no rules, every incoming SMS goes to all enabled channels. Add rules to forward only matching messages, or to send different messages to different channels.</p>

<div class="grid md:grid-cols-2 gap-6">
    <div class="space-y-3">
        @forelse ($rules as $rule)
            <div class="bg-white rounded-2xl shadow-sm p-4">
                <div class="flex items-center justify-between">
                    <span class="font-medium">{{ $rule->name ?: 'Rule #'.$rule->id }}</span>
                    <span class="text-sm {{ $rule->enabled ? 'text-emerald-600' : 'text-slate-400' }}">{{ $rule->enabled ? 'enabled' : 'disabled' }}</span>
                </div>
                <div class="text-xs text-slate-500 mt-1">
                    match {{ $rule->match_type }} —
                    sender: {{ $rule->match_sender ?: 'any' }}, body: {{ $rule->match_body ?: 'any' }}
                </div>
                <div class="text-xs text-slate-500 mt-1">→ {{ $rule->channels->pluck('label')->map(fn($l)=>$l ?: '(channel)')->join(', ') ?: 'no channels' }}</div>
                <form method="POST" action="{{ route('rules.destroy', $rule) }}" class="mt-2 text-right" onsubmit="return confirm('Remove rule?')">@csrf @method('DELETE')
                    <button class="text-xs text-rose-600 hover:underline">Remove</button>
                </form>
            </div>
        @empty
            <p class="text-slate-400 text-sm">No rules — all messages forward to every enabled channel.</p>
        @endforelse
    </div>

    <div class="bg-white rounded-2xl shadow-sm p-5">
        <h2 class="font-semibold mb-3">Add a rule</h2>
        <form method="POST" action="{{ route('rules.store') }}" class="space-y-3">@csrf
            <input name="name" placeholder="Rule name" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            <input name="match_sender" placeholder="Match sender (blank = any)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            <input name="match_body" placeholder="Match body text (blank = any)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            <select name="match_type" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <option value="contains">contains</option>
                <option value="exact">exact</option>
                <option value="regex">regex</option>
            </select>
            <input name="priority" type="number" value="100" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            <div>
                <label class="block text-sm font-medium mb-1">Forward to</label>
                @forelse ($channels as $channel)
                    <label class="flex items-center gap-2 text-sm py-1">
                        <input type="checkbox" name="channels[]" value="{{ $channel->id }}">
                        {{ $channel->label ?: ucfirst($channel->type) }} <span class="text-slate-400">({{ $channel->type }})</span>
                    </label>
                @empty
                    <p class="text-xs text-slate-400">Add a channel first.</p>
                @endforelse
            </div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="enabled" value="1" checked> Enabled</label>
            <button class="w-full rounded-lg bg-indigo-600 text-white py-2 font-medium hover:bg-indigo-700">Add rule</button>
        </form>
    </div>
</div>
@endsection
