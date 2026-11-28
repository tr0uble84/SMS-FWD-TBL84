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
     */
    public function process(MessageLog $log): void
    {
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
        $c = (array) $channel->config;
        $title = 'SMS from '.($log->sms_from ?: 'unknown');
        $text = $this->bodyText($log);

        match ($channel->type) {
            'email' => $this->deliverEmail($c, $log, $title, $text),
            'gmail' => $this->deliverGmail($c, $title, $text),
            'telegram' => $this->deliverTelegram($c, $text),
            'webhook' => $this->deliverWebhook($c, $log),
            'discord' => $this->postOk(Http::asJson()->post($c['url'] ?? '', ['content' => $text])),
            'slack' => $this->postOk(Http::asJson()->post($c['url'] ?? '', ['text' => $text])),
            'bark' => $this->deliverBark($c, $title, $text),
            'ntfy' => $this->deliverNtfy($c, $title, $text),
            'gotify' => $this->deliverGotify($c, $title, $text),
            'pushover' => $this->deliverPushover($c, $title, $text),
            'feishu' => $this->deliverFeishu($c, $text),
            'dingtalk' => $this->deliverDingtalk($c, $text),
            'wecom' => $this->postOk(Http::asJson()->post($c['url'] ?? '', ['msgtype' => 'text', 'text' => ['content' => $text]])),
            'pushplus' => $this->deliverPushplus($c, $title, $text),
            'serverchan' => $this->deliverServerchan($c, $title, $text),
            default => throw new \RuntimeException("Unknown channel type {$channel->type}"),
        };
    }

    private function deliverEmail(array $c, MessageLog $log, string $title, string $text): void
    {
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
            ->subject($title)
            ->text($text);

        $mailer->send($email);
    }

    /**
     * Send via the user's connected Gmail (OAuth). Delivers the forwarded SMS
     * from their own account to their own inbox.
     */
    private function deliverGmail(array $c, string $title, string $text): void
    {
        $email = $c['email'] ?? '';
        $refresh = $c['refresh_token'] ?? '';

        // Exchange refresh token for a short-lived access token.
        $tok = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'refresh_token' => $refresh,
            'grant_type' => 'refresh_token',
        ]);
        if (! $tok->successful()) {
            throw new \RuntimeException('Gmail auth refresh failed: '.$tok->status());
        }
        $access = $tok->json('access_token');

        $mime = "From: {$email}\r\nTo: {$email}\r\n"
            .'Subject: '.$this->encodeHeader($title)."\r\n"
            ."MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n"
            .$text;
        $raw = rtrim(strtr(base64_encode($mime), '+/', '-_'), '=');

        $this->postOk(Http::withToken($access)
            ->post('https://gmail.googleapis.com/gmail/v1/users/me/messages/send', ['raw' => $raw]));
    }

    private function encodeHeader(string $s): string
    {
        return '=?UTF-8?B?'.base64_encode($s).'?=';
    }

    private function deliverTelegram(array $c, string $text): void
    {
        $this->postOk(Http::asForm()->post('https://api.telegram.org/bot'.($c['bot_token'] ?? '').'/sendMessage', [
            'chat_id' => $c['chat_id'] ?? '',
            'text' => $text,
            'disable_web_page_preview' => true,
        ]));
    }

    private function deliverWebhook(array $c, MessageLog $log): void
    {
        $req = Http::asJson();
        if (filled($c['secret'] ?? null)) {
            $req = $req->withHeaders(['X-SMSFWD-Secret' => $c['secret']]);
        }
        $this->postOk($req->post($c['url'] ?? '', [
            'from' => $log->sms_from,
            'body' => $log->sms_body,
            'received_at' => optional($log->received_at)->toIso8601String(),
        ]));
    }

    private function deliverBark(array $c, string $title, string $text): void
    {
        $server = rtrim($c['server'] ?? 'https://api.day.app', '/');
        $key = $c['device_key'] ?? '';
        $this->postOk(Http::asJson()->post("{$server}/{$key}", ['title' => $title, 'body' => $text]));
    }

    private function deliverNtfy(array $c, string $title, string $text): void
    {
        $server = rtrim($c['server'] ?? 'https://ntfy.sh', '/');
        $topic = $c['topic'] ?? '';
        $req = Http::withHeaders(['Title' => $title]);
        if (filled($c['token'] ?? null)) {
            $req = $req->withToken($c['token']);
        }
        $this->postOk($req->withBody($text, 'text/plain')->post("{$server}/{$topic}"));
    }

    private function deliverGotify(array $c, string $title, string $text): void
    {
        $server = rtrim($c['server'] ?? '', '/');
        $token = $c['app_token'] ?? '';
        $this->postOk(Http::asJson()->post("{$server}/message?token={$token}", [
            'title' => $title, 'message' => $text, 'priority' => 5,
        ]));
    }

    private function deliverPushover(array $c, string $title, string $text): void
    {
        $this->postOk(Http::asForm()->post('https://api.pushover.net/1/messages.json', [
            'token' => $c['app_token'] ?? '',
            'user' => $c['user_key'] ?? '',
            'title' => $title,
            'message' => $text,
        ]));
    }

    private function deliverFeishu(array $c, string $text): void
    {
        $payload = ['msg_type' => 'text', 'content' => ['text' => $text]];
        if (filled($c['secret'] ?? null)) {
            $ts = (string) time();
            $payload['timestamp'] = $ts;
            $payload['sign'] = base64_encode(hash_hmac('sha256', '', $ts."\n".$c['secret'], true));
        }
        $this->postOk(Http::asJson()->post($c['url'] ?? '', $payload));
    }

    private function deliverDingtalk(array $c, string $text): void
    {
        $url = $c['url'] ?? '';
        if (filled($c['secret'] ?? null)) {
            $ts = (string) round(microtime(true) * 1000);
            $sign = urlencode(base64_encode(hash_hmac('sha256', $ts."\n".$c['secret'], $c['secret'], true)));
            $url .= (str_contains($url, '?') ? '&' : '?')."timestamp={$ts}&sign={$sign}";
        }
        $this->postOk(Http::asJson()->post($url, ['msgtype' => 'text', 'text' => ['content' => $text]]));
    }

    private function deliverPushplus(array $c, string $title, string $text): void
    {
        $payload = ['token' => $c['token'] ?? '', 'title' => $title, 'content' => $text];
        if (filled($c['topic'] ?? null)) {
            $payload['topic'] = $c['topic'];
        }
        $this->postOk(Http::asJson()->post('https://www.pushplus.plus/send', $payload));
    }

    private function deliverServerchan(array $c, string $title, string $text): void
    {
        $key = $c['sendkey'] ?? '';
        $this->postOk(Http::asForm()->post("https://sctapi.ftqq.com/{$key}.send", [
            'title' => $title, 'desp' => $text,
        ]));
    }

    private function postOk($response): void
    {
        if (! $response->successful()) {
            throw new \RuntimeException('HTTP '.$response->status().' '.mb_substr((string) $response->body(), 0, 200));
        }
    }

    private function bodyText(MessageLog $log): string
    {
        return "From: {$log->sms_from}\n"
            .'Time: '.optional($log->received_at)->toDateTimeString()."\n\n"
            .$log->sms_body;
    }
}
