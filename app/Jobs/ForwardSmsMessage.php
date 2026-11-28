<?php

namespace App\Jobs;

use App\Models\MessageLog;
use App\Services\ForwardingService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ForwardSmsMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $backoff = 20;

    public function __construct(public int $messageLogId) {}

    public function handle(ForwardingService $forwarder): void
    {
        $log = MessageLog::with('user')->find($this->messageLogId);

        if (! $log || ! $log->user) {
            return;
        }

        $forwarder->process($log);
    }
}
