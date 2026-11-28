<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use Illuminate\Http\Request;

class ChannelController extends Controller
{
    public function index(Request $request)
    {
        return view('channels.index', [
            'channels' => $request->user()->channels()->latest()->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', 'in:email,telegram,webhook'],
            'label' => ['nullable', 'string', 'max:255'],
        ]);

        $channel = $request->user()->channels()->create([
            'type' => $data['type'],
            'label' => $data['label'] ?? null,
            'enabled' => true,
            'config' => $this->configFor($request, $data['type'], []),
        ]);

        return redirect()->route('channels.index')->with('status', ucfirst($channel->type).' channel added.');
    }

    public function update(Request $request, Channel $channel)
    {
        $this->authorizeOwner($request, $channel);

        $request->validate(['label' => ['nullable', 'string', 'max:255']]);

        $channel->update([
            'label' => $request->input('label'),
            'enabled' => $request->boolean('enabled'),
            'config' => $this->configFor($request, $channel->type, (array) $channel->config),
        ]);

        return redirect()->route('channels.index')->with('status', 'Channel updated.');
    }

    public function destroy(Request $request, Channel $channel)
    {
        $this->authorizeOwner($request, $channel);
        $channel->delete();

        return redirect()->route('channels.index')->with('status', 'Channel removed.');
    }

    /** Build the config array per type; preserve existing secret if left blank. */
    private function configFor(Request $request, string $type, array $existing): array
    {
        $keep = fn (string $key, string $input) => filled($request->input($input))
            ? $request->input($input)
            : ($existing[$key] ?? null);

        return match ($type) {
            'email' => [
                'host' => $request->input('host', $existing['host'] ?? 'smtp.mandrillapp.com'),
                'port' => (int) $request->input('port', $existing['port'] ?? 587),
                'username' => $request->input('username', $existing['username'] ?? null),
                'password' => $keep('password', 'password'),
                'from' => $request->input('from', $existing['from'] ?? null),
                'to' => $request->input('to', $existing['to'] ?? null),
            ],
            'telegram' => [
                'bot_token' => $keep('bot_token', 'bot_token'),
                'chat_id' => $request->input('chat_id', $existing['chat_id'] ?? null),
            ],
            'webhook' => [
                'url' => $request->input('url', $existing['url'] ?? null),
                'secret' => $keep('secret', 'secret'),
            ],
            default => [],
        };
    }

    private function authorizeOwner(Request $request, Channel $channel): void
    {
        abort_unless($channel->user_id === $request->user()->id, 403);
    }
}
