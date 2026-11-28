<?php

namespace App\Support;

/**
 * Single source of truth for the forwarding channel types a user can create.
 * Used by the create/edit form (fields to render), the controller (validation
 * + building the stored config, preserving blanked secrets) and the
 * ForwardingService (delivery). Add a type here + a deliver method in
 * ForwardingService and it shows up everywhere.
 *
 * Each field: name, label, type (text|number|password), secret (bool),
 * default, placeholder, required.
 */
class ChannelTypes
{
    public static function all(): array
    {
        return [
            'gmail' => [
                'label' => 'Gmail (connect account)',
                'oauth' => 'google',   // created via OAuth, not the manual form
                'fields' => [],
            ],
            'email' => [
                'label' => 'Email (SMTP)',
                'fields' => [
                    ['name' => 'host', 'label' => 'SMTP host', 'default' => 'smtp.mandrillapp.com', 'required' => true],
                    ['name' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => '587', 'required' => true],
                    ['name' => 'username', 'label' => 'Username', 'required' => true],
                    ['name' => 'password', 'label' => 'Password / API key', 'type' => 'password', 'secret' => true],
                    ['name' => 'from', 'label' => 'From address', 'required' => true],
                    ['name' => 'to', 'label' => 'To address', 'required' => true],
                ],
            ],
            'telegram' => [
                'label' => 'Telegram',
                'fields' => [
                    ['name' => 'bot_token', 'label' => 'Bot token', 'type' => 'password', 'secret' => true, 'required' => true],
                    ['name' => 'chat_id', 'label' => 'Chat ID or @channel', 'required' => true],
                ],
            ],
            'webhook' => [
                'label' => 'Webhook (JSON POST)',
                'fields' => [
                    ['name' => 'url', 'label' => 'Webhook URL', 'secret' => true, 'required' => true],
                    ['name' => 'secret', 'label' => 'Shared secret (optional)', 'type' => 'password', 'secret' => true],
                ],
            ],
            'discord' => [
                'label' => 'Discord',
                'fields' => [
                    ['name' => 'url', 'label' => 'Discord webhook URL', 'secret' => true, 'required' => true],
                ],
            ],
            'slack' => [
                'label' => 'Slack',
                'fields' => [
                    ['name' => 'url', 'label' => 'Slack incoming webhook URL', 'secret' => true, 'required' => true],
                ],
            ],
            'bark' => [
                'label' => 'Bark (iOS)',
                'fields' => [
                    ['name' => 'server', 'label' => 'Server', 'default' => 'https://api.day.app', 'required' => true],
                    ['name' => 'device_key', 'label' => 'Device key', 'type' => 'password', 'secret' => true, 'required' => true],
                ],
            ],
            'ntfy' => [
                'label' => 'ntfy',
                'fields' => [
                    ['name' => 'server', 'label' => 'Server', 'default' => 'https://ntfy.sh', 'required' => true],
                    ['name' => 'topic', 'label' => 'Topic', 'required' => true],
                    ['name' => 'token', 'label' => 'Access token (optional)', 'type' => 'password', 'secret' => true],
                ],
            ],
            'gotify' => [
                'label' => 'Gotify',
                'fields' => [
                    ['name' => 'server', 'label' => 'Server URL', 'required' => true],
                    ['name' => 'app_token', 'label' => 'App token', 'type' => 'password', 'secret' => true, 'required' => true],
                ],
            ],
            'pushover' => [
                'label' => 'Pushover',
                'fields' => [
                    ['name' => 'app_token', 'label' => 'API token', 'type' => 'password', 'secret' => true, 'required' => true],
                    ['name' => 'user_key', 'label' => 'User key', 'type' => 'password', 'secret' => true, 'required' => true],
                ],
            ],
            'feishu' => [
                'label' => 'Feishu / Lark',
                'fields' => [
                    ['name' => 'url', 'label' => 'Bot webhook URL', 'secret' => true, 'required' => true],
                    ['name' => 'secret', 'label' => 'Sign secret (optional)', 'type' => 'password', 'secret' => true],
                ],
            ],
            'dingtalk' => [
                'label' => 'DingTalk',
                'fields' => [
                    ['name' => 'url', 'label' => 'Bot webhook URL', 'secret' => true, 'required' => true],
                    ['name' => 'secret', 'label' => 'Sign secret (optional)', 'type' => 'password', 'secret' => true],
                ],
            ],
            'wecom' => [
                'label' => 'WeCom (企业微信) bot',
                'fields' => [
                    ['name' => 'url', 'label' => 'Group bot webhook URL', 'secret' => true, 'required' => true],
                ],
            ],
            'pushplus' => [
                'label' => 'PushPlus',
                'fields' => [
                    ['name' => 'token', 'label' => 'Token', 'type' => 'password', 'secret' => true, 'required' => true],
                    ['name' => 'topic', 'label' => 'Group topic (optional)'],
                ],
            ],
            'serverchan' => [
                'label' => 'ServerChan (Server酱)',
                'fields' => [
                    ['name' => 'sendkey', 'label' => 'SendKey', 'type' => 'password', 'secret' => true, 'required' => true],
                ],
            ],
        ];
    }

    public static function types(): array
    {
        return array_keys(self::all());
    }

    /** Types the user creates from the manual add-channel form (excludes OAuth). */
    public static function manualTypes(): array
    {
        return array_filter(self::all(), fn ($def) => empty($def['oauth']));
    }

    public static function isOauth(string $type): bool
    {
        return ! empty(self::all()[$type]['oauth'] ?? null);
    }

    public static function fields(string $type): array
    {
        return self::all()[$type]['fields'] ?? [];
    }

    public static function label(string $type): string
    {
        return self::all()[$type]['label'] ?? ucfirst($type);
    }

    /** All field names across every type that should be treated as secret. */
    public static function secretKeys(): array
    {
        // Base secrets not tied to a visible field (e.g. OAuth tokens).
        $keys = ['refresh_token', 'access_token'];
        foreach (self::all() as $def) {
            foreach ($def['fields'] as $f) {
                if (! empty($f['secret'])) {
                    $keys[] = $f['name'];
                }
            }
        }

        return array_values(array_unique($keys));
    }
}
