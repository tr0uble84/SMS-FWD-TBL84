@extends('layouts.app')
@section('title', 'Channels')
@section('content')
@php use App\Support\ChannelTypes; @endphp
<div class="flex items-center justify-between mb-4">
    <h1 class="text-xl font-semibold">Forwarding channels</h1>
</div>
<p class="text-sm text-slate-500 mb-4">Add any destinations you want your SMS forwarded to. Credentials are yours and stored encrypted.</p>

<div class="grid md:grid-cols-2 gap-6">
    <div class="space-y-3">
        @forelse ($channels as $channel)
            <div class="bg-white rounded-2xl shadow-sm p-4">
                <div class="flex items-center justify-between">
                    <div>
                        <span class="inline-block text-xs uppercase tracking-wide px-2 py-0.5 rounded bg-slate-100 text-slate-600">{{ ChannelTypes::label($channel->type) }}</span>
                        <span class="ml-2 font-medium">{{ $channel->label ?: ChannelTypes::label($channel->type) }}</span>
                    </div>
                    <span class="text-sm {{ $channel->enabled ? 'text-emerald-600' : 'text-slate-400' }}">{{ $channel->enabled ? 'enabled' : 'disabled' }}</span>
                </div>
                <dl class="mt-2 text-xs text-slate-500 grid grid-cols-2 gap-1">
                    @foreach ($channel->safeConfig() as $k => $v)
                        @if(filled($v))<div><span class="text-slate-400">{{ $k }}:</span> {{ is_scalar($v) ? $v : json_encode($v) }}</div>@endif
                    @endforeach
                </dl>
                <form method="POST" action="{{ route('channels.destroy', $channel) }}" class="mt-3 text-right"
                      onsubmit="return confirm('Remove this channel?')">@csrf @method('DELETE')
                    <button class="text-xs text-rose-600 hover:underline">Remove</button>
                </form>
            </div>
        @empty
            <p class="text-slate-400 text-sm">No channels yet. Add one on the right.</p>
        @endforelse
    </div>

    <div class="space-y-6">
    @if ($gmailEnabled)
    <div class="bg-white rounded-2xl shadow-sm p-5">
        <h2 class="font-semibold mb-1">Connect your Gmail</h2>
        <p class="text-sm text-slate-500 mb-3">One click — sign in with Google and your texts forward to your Gmail. No password or app setup.</p>
        <a href="{{ route('oauth.google.redirect') }}"
           class="inline-flex items-center gap-2 rounded-lg border border-slate-300 px-4 py-2 font-medium hover:bg-slate-50">
            <svg width="18" height="18" viewBox="0 0 48 48"><path fill="#EA4335" d="M24 9.5c3.5 0 6.6 1.2 9.1 3.6l6.8-6.8C35.9 2.4 30.3 0 24 0 14.6 0 6.4 5.4 2.6 13.2l7.9 6.1C12.4 13.2 17.7 9.5 24 9.5z"/><path fill="#4285F4" d="M46.1 24.6c0-1.6-.1-3.1-.4-4.6H24v9.1h12.4c-.5 2.9-2.1 5.3-4.6 7l7.1 5.5c4.2-3.9 6.8-9.6 6.8-17z"/><path fill="#FBBC05" d="M10.5 28.3c-.5-1.4-.8-2.9-.8-4.3s.3-3 .8-4.3l-7.9-6.1C1 16.9 0 20.3 0 24s1 7.1 2.6 10.4l7.9-6.1z"/><path fill="#34A853" d="M24 48c6.3 0 11.6-2.1 15.5-5.7l-7.1-5.5c-2 1.3-4.5 2.1-8.4 2.1-6.3 0-11.6-3.7-13.5-9.1l-7.9 6.1C6.4 42.6 14.6 48 24 48z"/></svg>
            Add my Gmail account
        </a>
    </div>
    @endif

    <div class="bg-white rounded-2xl shadow-sm p-5">
        <h2 class="font-semibold mb-3">Add a channel</h2>
        <form method="POST" action="{{ route('channels.store') }}" class="space-y-3" id="channelForm">@csrf
            <div>
                <label class="block text-sm font-medium mb-1">Type</label>
                <select name="type" id="channelType" class="w-full rounded-lg border border-slate-300 px-3 py-2" onchange="toggleFields()">
                    @foreach ($types as $key => $def)
                        <option value="{{ $key }}">{{ $def['label'] }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium mb-1">Label</label>
                <input name="label" class="w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="Optional name">
            </div>

            @foreach ($types as $key => $def)
                <div class="fieldset space-y-2 {{ $loop->first ? '' : 'hidden' }}" data-type="{{ $key }}">
                    @foreach ($def['fields'] as $f)
                        <input
                            name="{{ $f['name'] }}"
                            type="{{ $f['type'] ?? 'text' }}"
                            value="{{ $f['default'] ?? '' }}"
                            placeholder="{{ $f['label'] }}"
                            class="w-full rounded-lg border border-slate-300 px-3 py-2">
                    @endforeach
                </div>
            @endforeach

            <button class="w-full rounded-lg bg-indigo-600 text-white py-2 font-medium hover:bg-indigo-700">Add channel</button>
        </form>
    </div>
    </div>
</div>

<script>
function toggleFields() {
    var t = document.getElementById('channelType').value;
    document.querySelectorAll('#channelForm .fieldset').forEach(function (el) {
        var on = el.dataset.type === t;
        el.classList.toggle('hidden', !on);
        // Disable hidden inputs so they aren't submitted.
        el.querySelectorAll('input').forEach(function (i) { i.disabled = !on; });
    });
}
toggleFields();
</script>
@endsection
