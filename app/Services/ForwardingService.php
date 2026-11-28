<?php

namespace App\Services;

use App\Models\Channel;
use App\Models\MessageLog;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;

class ForwardingService
{
    /**
     * Forward one logged message to the user's matching channels.
     * Returns the per-channel result array and sets the log status.
     */
    public function process(MessageLog $log): void
    {
        $user = $log->user;
        $channels = $this->targetChannels($log);

        if ($channels->isEmpty()) {
            $log->update(['status' => 'skipped', 'results' => [['note' => 'no matching enabled channel']]]);

            return;
        }

        $results = [];
        $ok = 0;

        foreach ($channels as $channel) {
            try {
                $this->deliver($channel, $log);
                $results[] = ['channel_id' => $channel->id, 'type' => $channel->type, 'ok' => true];
                $ok++;
            } catch (\Throwable $e) {
                $results[] = ['channel_id' => $channel->id, 'type' => $channel->type, 'ok' => false, 'error' => $e->getMessage()];
            }
        }

        $status = $ok === 0 ? 'failed' : ($ok === $channels->count() ? 'forwarded' : 'partial');
        $log->update(['status' => $status, 'results' => $results]);
    }

    /**
     * Channels to forward to: the union of enabled channels on the user's
     * matching enabled rules. If the user has no rules at all, fall back to
     * every enabled channel.
     */
    private function targetChannels(MessageLog $log)
    {
        $user = $log->user;
        $rules = $user->rules()->where('enabled', true)->orderBy('priority')->with('channels')->get();

        if ($rules->isEmpty()) {
            return $user->channels()->where('enabled', true)->get();
        }

        return $rules
            ->filter(fn ($rule) => $rule->matches($log->sms_from, $log->sms_body))
            ->flatMap->channels
            ->where('enabled', true)
            ->unique('id')
            ->values();
    }

    private function deliver(Channel $channel, MessageLog $log): void
    {
        match ($channel->type) {
            'email' => $this->deliverEmail($channel, $log),
            'telegram' => $this->deliverTelegram($channel, $log),
            'webhook' => $this->deliverWebhook($channel, $log),
            default => throw new \RuntimeException("Unknown channel type {$channel->type}"),
        };
    }

    private function deliverEmail(Channel $channel, MessageLog $log): void
    {
        $c = $channel->config;
        $host = $c['host'] ?? '';
        $port = (int) ($c['port'] ?? 587);
        $user = $c['username'] ?? '';
        $pass = $c['password'] ?? '';
        $scheme = $port === 465 ? 'smtps' : 'smtp';

        $dsn = sprintf('%s://%s:%s@%s:%d', $scheme, rawurlencode($user), rawurlencode($pass), $host, $port);
        $mailer = new Mailer(Transport::fromDsn($dsn));

        $email = (new Email())
            ->from($c['from'] ?? $user)
            ->to($c['to'] ?? $user)
            ->subject('SMS from '.($log->sms_from ?: 'unknown'))
            ->text($this->bodyText($log));

        $mailer->send($email);
    }

    private function deliverTelegram(Channel $channel, MessageLog $log): void
    {
        $c = $channel->config;
        $token = $c['bot_token'] ?? '';
        $chatId = $c['chat_id'] ?? '';

        $resp = Http::asForm()->post("https://api.telegram.org/bot{$token}/sendMessage", [
            'chat_id' => $chatId,
            'text' => $this->bodyText($log),
            'disable_web_page_preview' => true,
        ]);

        if (! $resp->successful()) {
            throw new \RuntimeException('Telegram API error: '.$resp->status().' '.$resp->body());
        }
    }

    private function deliverWebhook(Channel $channel, MessageLog $log): void
    {
        $c = $channel->config;
        $req = Http::asJson();
        if (filled($c['secret'] ?? null)) {
            $req = $req->withHeaders(['X-SMSFWD-Secret' => $c['secret']]);
        }

        $resp = $req->post($c['url'] ?? '', [
            'from' => $log->sms_from,
            'body' => $log->sms_body,
            'received_at' => optional($log->received_at)->toIso8601String(),
        ]);

        if (! $resp->successful()) {
            throw new \RuntimeException('Webhook error: '.$resp->status());
        }
    }

    private function bodyText(MessageLog $log): string
    {
        return "From: {$log->sms_from}\n"
            ."Time: ".optional($log->received_at)->toDateTimeString()."\n\n"
            .$log->sms_body;
    }
}
