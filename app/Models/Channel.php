<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Channel extends Model
{
    protected $fillable = [
        'user_id', 'type', 'label', 'enabled', 'config',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            // Credentials are the user's own and are encrypted at rest.
            'config' => 'encrypted:array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rules(): BelongsToMany
    {
        return $this->belongsToMany(Rule::class, 'rule_channel');
    }

    /**
     * Config with secrets masked — safe to send to the browser / API.
     *
     * @return array<string, mixed>
     */
    public function safeConfig(): array
    {
        $secretKeys = \App\Support\ChannelTypes::secretKeys();
        $out = [];
        foreach ((array) $this->config as $k => $v) {
            $out[$k] = in_array($k, $secretKeys, true) && filled($v) ? '********' : $v;
        }

        return $out;
    }
}
