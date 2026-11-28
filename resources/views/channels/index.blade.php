@extends('layouts.app')
@section('title', 'Channels')
@section('content')
<div class="flex items-center justify-between mb-4">
    <h1 class="text-xl font-semibold">Forwarding channels</h1>
</div>

<div class="grid md:grid-cols-2 gap-6">
    <div class="space-y-3">
        @forelse ($channels as $channel)
            <div class="bg-white rounded-2xl shadow-sm p-4">
                <div class="flex items-center justify-between">
                    <div>
                        <span class="inline-block text-xs uppercase tracking-wide px-2 py-0.5 rounded bg-slate-100 text-slate-600">{{ $channel->type }}</span>
                        <span class="ml-2 font-medium">{{ $channel->label ?: ucfirst($channel->type) }}</span>
                    </div>
                    <span class="text-sm {{ $channel->enabled ? 'text-emerald-600' : 'text-slate-400' }}">{{ $channel->enabled ? 'enabled' : 'disabled' }}</span>
                </div>
                <dl class="mt-2 text-xs text-slate-500 grid grid-cols-2 gap-1">
                    @foreach ($channel->safeConfig() as $k => $v)
                        <div><span class="text-slate-400">{{ $k }}:</span> {{ is_scalar($v) ? $v : json_encode($v) }}</div>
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

    <div class="bg-white rounded-2xl shadow-sm p-5">
        <h2 class="font-semibold mb-3">Add a channel</h2>
        <form method="POST" action="{{ route('channels.store') }}" class="space-y-3" id="channelForm">@csrf
            <div>
                <label class="block text-sm font-medium mb-1">Type</label>
                <select name="type" id="channelType" class="w-full rounded-lg border border-slate-300 px-3 py-2" onchange="toggleFields()">
                    <option value="email">Email (SMTP)</option>
                    <option value="telegram">Telegram</option>
                    <option value="webhook">Webhook</option>
                </select>
            </div>
            <div>
                <label class="block text-sm font-medium mb-1">Label</label>
                <input name="label" class="w-full rounded-lg border border-slate-300 px-3 py-2" placeholder="Optional name">
            </div>

            <div class="fieldset" data-type="email">
                <input name="host" value="smtp.mandrillapp.com" placeholder="SMTP host" class="w-full mb-2 rounded-lg border border-slate-300 px-3 py-2">
                <input name="port" value="587" placeholder="Port" class="w-full mb-2 rounded-lg border border-slate-300 px-3 py-2">
                <input name="username" placeholder="SMTP username" class="w-full mb-2 rounded-lg border border-slate-300 px-3 py-2">
                <input name="password" type="password" placeholder="SMTP password / API key" class="w-full mb-2 rounded-lg border border-slate-300 px-3 py-2">
                <input name="from" placeholder="From address" class="w-full mb-2 rounded-lg border border-slate-300 px-3 py-2">
                <input name="to" placeholder="To address" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            <div class="fieldset hidden" data-type="telegram">
                <input name="bot_token" placeholder="Bot token" class="w-full mb-2 rounded-lg border border-slate-300 px-3 py-2">
                <input name="chat_id" placeholder="Chat ID or @channel" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>
            <div class="fieldset hidden" data-type="webhook">
                <input name="url" placeholder="Webhook URL" class="w-full mb-2 rounded-lg border border-slate-300 px-3 py-2">
                <input name="secret" placeholder="Shared secret (optional)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
            </div>

            <button class="w-full rounded-lg bg-indigo-600 text-white py-2 font-medium hover:bg-indigo-700">Add channel</button>
        </form>
    </div>
</div>

<script>
function toggleFields() {
    var t = document.getElementById('channelType').value;
    document.querySelectorAll('#channelForm .fieldset').forEach(function (el) {
        el.classList.toggle('hidden', el.dataset.type !== t);
    });
}
toggleFields();
</script>
@endsection
