<?php

namespace App\Http\Controllers;

use App\Models\Channel;
use App\Support\ChannelTypes;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChannelController extends Controller
{
    public function index(Request $request)
    {
        return view('channels.index', [
            'channels' => $request->user()->channels()->latest()->get(),
            'types' => ChannelTypes::manualTypes(),
            'gmailEnabled' => filled(config('services.google.client_id')),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(ChannelTypes::manualTypes()))],
            'label' => ['nullable', 'string', 'max:255'],
        ]);

        $channel = $request->user()->channels()->create([
            'type' => $data['type'],
            'label' => $data['label'] ?? null,
            'enabled' => true,
            'config' => $this->configFor($request, $data['type'], []),
        ]);

        return redirect()->route('channels.index')->with('status', ChannelTypes::label($channel->type).' channel added.');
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

    /**
     * Build the config array from the type's declared fields. A blank secret
     * field preserves the previously stored value (so editing a channel doesn't
     * wipe its password/token).
     */
    private function configFor(Request $request, string $type, array $existing): array
    {
        $config = [];
        foreach (ChannelTypes::fields($type) as $field) {
            $name = $field['name'];
            $input = $request->input($name);
            $isSecret = ! empty($field['secret']);

            if ($isSecret && (is_null($input) || $input === '')) {
                $value = $existing[$name] ?? null; // keep existing secret
            } elseif (is_null($input) || $input === '') {
                $value = $existing[$name] ?? ($field['default'] ?? null);
            } else {
                $value = ($field['type'] ?? 'text') === 'number' ? (int) $input : $input;
            }

            $config[$name] = $value;
        }

        return $config;
    }

    private function authorizeOwner(Request $request, Channel $channel): void
    {
        abort_unless($channel->user_id === $request->user()->id, 403);
    }
}
