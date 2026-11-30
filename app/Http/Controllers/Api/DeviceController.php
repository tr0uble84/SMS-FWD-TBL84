<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ForwardSmsMessage;
use App\Models\Device;
use App\Models\MessageLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeviceController extends Controller
{
    /**
     * Resolve the Device this token belongs to, scoped to the token's user.
     * Token name is "device:{id}" (see AuthController::login).
     */
    private function currentDevice(Request $request): ?Device
    {
        $name = $request->user()->currentAccessToken()->name ?? '';
        $id = str_starts_with($name, 'device:') ? (int) substr($name, 7) : 0;

        return $request->user()->devices()->find($id);
    }

    /**
     * Minimal config the device needs. Deliberately contains NO forwarding
     * credentials — forwarding happens server-side, so the user's SMTP /
     * Telegram secrets never reach the phone.
     */
    public function config(Request $request): JsonResponse
    {
        $device = $this->currentDevice($request);
        $device?->update(['last_seen_at' => now(), 'app_version' => $request->input('app_version')]);

        $user = $request->user();

        return response()->json([
            'forwarding_enabled' => (bool) ($device?->forwarding_enabled ?? false) && $user->isActive(),
            'device' => $device ? ['id' => $device->id, 'name' => $device->name] : null,
            'has_channels' => $user->channels()->where('enabled', true)->exists(),
        ]);
    }

    /** Ingest one incoming SMS from the device and queue forwarding. */
    public function ingest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string'],
            'received_at' => ['nullable', 'date'],
        ]);

        $user = $request->user();
        $device = $this->currentDevice($request);

        if (! $user->isActive() || ! $device || ! $device->forwarding_enabled) {
            return response()->json(['status' => 'skipped', 'reason' => 'forwarding disabled'], 202);
        }

        $device->update(['last_seen_at' => now()]);

        $log = MessageLog::create([
            'user_id' => $user->id,
            'device_id' => $device->id,
            'direction' => 'in',
            'peer' => $data['from'] ?? null,
            'sms_from' => $data['from'] ?? null,
            'sms_body' => $data['body'] ?? null,
            'received_at' => $data['received_at'] ?? now(),
            'status' => 'pending',
        ]);

        ForwardSmsMessage::dispatch($log->id);

        return response()->json(['status' => 'queued', 'log_id' => $log->id], 202);
    }

    /**
     * Outbound queue for this device: messages the portal has queued to be
     * sent from the phone's SIM. Returns queued items and marks them 'sending'
     * so repeated polls don't hand the same message out twice. The app sends
     * each via SmsManager, then confirms with POST /device/sent.
     */
    public function outbox(Request $request): JsonResponse
    {
        $device = $this->currentDevice($request);
        if (! $device) {
            return response()->json(['messages' => []]);
        }
        $device->update(['last_seen_at' => now()]);

        $pending = $request->user()->messageLogs()
            ->where('device_id', $device->id)
            ->where('direction', 'out')
            ->where('status', 'queued')
            ->orderBy('id')
            ->limit(50)
            ->get();

        $out = $pending->map(fn ($m) => [
            'id' => $m->id,
            'to' => $m->sms_to,
            'body' => $m->sms_body,
        ])->values();

        if ($pending->isNotEmpty()) {
            MessageLog::whereIn('id', $pending->pluck('id'))->update(['status' => 'sending']);
        }

        return response()->json(['messages' => $out]);
    }

    /** The app reports the result of sending one outbound message. */
    public function sent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'integer'],
            'ok' => ['required', 'boolean'],
            'error' => ['nullable', 'string', 'max:500'],
        ]);

        $device = $this->currentDevice($request);
        $msg = $request->user()->messageLogs()
            ->where('direction', 'out')
            ->when($device, fn ($q) => $q->where('device_id', $device->id))
            ->find($data['id']);

        if (! $msg) {
            return response()->json(['ok' => false, 'error' => 'not found'], 404);
        }

        $msg->update([
            'status' => $data['ok'] ? 'sent' : 'failed',
            'results' => $data['ok'] ? null : [['error' => $data['error'] ?? 'send failed']],
        ]);

        return response()->json(['ok' => true]);
    }

    /** Lightweight keep-alive. */
    public function heartbeat(Request $request): JsonResponse
    {
        $device = $this->currentDevice($request);
        $device?->update(['last_seen_at' => now(), 'app_version' => $request->input('app_version')]);

        return response()->json(['ok' => true]);
    }
}
