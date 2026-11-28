<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Rule extends Model
{
    protected $fillable = [
        'user_id', 'name', 'enabled', 'match_sender', 'match_body', 'match_type', 'priority',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'priority' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(Channel::class, 'rule_channel');
    }

    /**
     * Does this rule match a given incoming SMS?
     */
    public function matches(?string $from, ?string $body): bool
    {
        return $this->matchField($this->match_sender, $from)
            && $this->matchField($this->match_body, $body);
    }

    private function matchField(?string $pattern, ?string $value): bool
    {
        if ($pattern === null || $pattern === '') {
            return true; // no constraint on this field
        }

        $value ??= '';

        return match ($this->match_type) {
            'exact' => $value === $pattern,
            'regex' => @preg_match('/'.str_replace('/', '\/', $pattern).'/i', $value) === 1,
            default => stripos($value, $pattern) !== false, // 'contains'
        };
    }
}
