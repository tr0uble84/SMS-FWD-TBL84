<?php

namespace App\Http\Controllers;

use App\Models\Rule;
use Illuminate\Http\Request;

class RuleController extends Controller
{
    public function index(Request $request)
    {
        return view('rules.index', [
            'rules' => $request->user()->rules()->with('channels')->orderBy('priority')->get(),
            'channels' => $request->user()->channels()->get(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateRule($request);
        $rule = $request->user()->rules()->create($data['rule']);
        $rule->channels()->sync($this->ownedChannelIds($request, $data['channels']));

        return redirect()->route('rules.index')->with('status', 'Rule created.');
    }

    public function update(Request $request, Rule $rule)
    {
        abort_unless($rule->user_id === $request->user()->id, 403);

        $data = $this->validateRule($request);
        $rule->update($data['rule']);
        $rule->channels()->sync($this->ownedChannelIds($request, $data['channels']));

        return redirect()->route('rules.index')->with('status', 'Rule updated.');
    }

    public function destroy(Request $request, Rule $rule)
    {
        abort_unless($rule->user_id === $request->user()->id, 403);
        $rule->delete();

        return redirect()->route('rules.index')->with('status', 'Rule removed.');
    }

    private function validateRule(Request $request): array
    {
        $v = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'match_sender' => ['nullable', 'string', 'max:255'],
            'match_body' => ['nullable', 'string', 'max:255'],
            'match_type' => ['required', 'in:contains,regex,exact'],
            'priority' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'enabled' => ['nullable', 'boolean'],
            'channels' => ['array'],
            'channels.*' => ['integer'],
        ]);

        return [
            'rule' => [
                'name' => $v['name'] ?? null,
                'match_sender' => $v['match_sender'] ?? null,
                'match_body' => $v['match_body'] ?? null,
                'match_type' => $v['match_type'],
                'priority' => $v['priority'] ?? 100,
                'enabled' => $request->boolean('enabled'),
            ],
            'channels' => $v['channels'] ?? [],
        ];
    }

    /** Only allow attaching channels the user owns. */
    private function ownedChannelIds(Request $request, array $ids): array
    {
        return $request->user()->channels()->whereIn('id', $ids)->pluck('id')->all();
    }
}
