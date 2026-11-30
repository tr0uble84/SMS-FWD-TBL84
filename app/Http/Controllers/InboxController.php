<?php

namespace App\Http\Controllers;

use App\Models\MessageLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InboxController extends Controller
{
    /** The conversation inbox page. */
    public function index(Request $request)
    {
        return view('inbox.index', [
            'devices' => $request->user()->devices()->latest('last_seen_at')->get(),
        ]);
    }

    /** One row per conversation (peer): latest message + unread count. */
    public function threads(Request $request): JsonResponse
    {
        $uid = $request->user()->id;

        // latest message id per peer
        $latest = MessageLog::where('user_id', $uid)
            ->whereNotNull('peer')->where('peer', '!=', '')
            ->select('peer', DB::raw('MAX(id) as maxid'))
            ->groupBy('peer')->orderByDesc('maxid')->get();

        $ids = $latest->pluck('maxid');
        $rowsById = MessageLog::whereIn('id', $ids)->get()->keyBy('id');

        // unread inbound per peer
        $unread = MessageLog::where('user_id', $uid)
            ->where('direction', 'in')->whereNull('read_at')
            ->select('peer', DB::raw('COUNT(*) as c'))
            ->groupBy('peer')->pluck('c', 'peer');

        $threads = $latest->map(function ($l) use ($rowsById, $unread) {
            $m = $rowsById->get($l->maxid);
            if (! $m) {
                return null;
            }

            return [
                'peer' => $m->peer,
                'last' => mb_substr((string) $m->sms_body, 0, 120),
                'dir' => $m->direction,
                'ts' => optional($m->created_at)->timestamp,
                'unread' => (int) ($unread[$m->peer] ?? 0),
            ];
        })->filter()->values();

        return response()->json([
            'threads' => $threads,
            'maxid' => (int) MessageLog::where('user_id', $uid)->max('id'),
        ]);
    }

    /** Full chain for one peer; marks inbound read. */
    public function thread(Request $request): JsonResponse
    {
        $uid = $request->user()->id;
        $peer = (string) $request->query('peer', '');

        $msgs = MessageLog::where('user_id', $uid)->where('peer', $peer)
            ->orderBy('id')->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'dir' => $m->direction,
                'body' => $m->sms_body,
                'ts' => optional($m->created_at)->timestamp,
                'status' => $m->status,
            ]);

        MessageLog::where('user_id', $uid)->where('peer', $peer)
            ->where('direction', 'in')->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['peer' => $peer, 'messages' => $msgs]);
    }

    /** New messages since an id, for polling. */
    public function poll(Request $request): JsonResponse
    {
        $uid = $request->user()->id;
        $after = (int) $request->query('after', 0);

        $msgs = MessageLog::where('user_id', $uid)->where('id', '>', $after)
            ->orderBy('id')->get()
            ->map(fn ($m) => [
                'id' => $m->id,
                'dir' => $m->direction,
                'peer' => $m->peer,
                'body' => $m->sms_body,
                'ts' => optional($m->created_at)->timestamp,
                'status' => $m->status,
            ]);

        return response()->json([
            'messages' => $msgs,
            'maxid' => (int) MessageLog::where('user_id', $uid)->max('id'),
        ]);
    }

    /** Queue an outbound message for the device to send via its SIM. */
    public function send(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to' => ['required', 'string', 'max:40'],
            'body' => ['required', 'string', 'max:2000'],
            'device_id' => ['nullable', 'integer'],
        ]);

        $user = $request->user();

        // target device: the one asked for (must be the user's), else latest seen
        $device = $data['device_id']
            ? $user->devices()->find($data['device_id'])
            : $user->devices()->latest('last_seen_at')->first();

        if (! $device) {
            return response()->json(['ok' => false, 'error' => 'No device registered. Install and sign in on the app first.'], 422);
        }

        $to = $this->normalize($data['to']);

        $msg = $user->messageLogs()->create([
            'device_id' => $device->id,
            'direction' => 'out',
            'peer' => $to,
            'sms_to' => $to,
            'sms_body' => $data['body'],
            'status' => 'queued',
        ]);

        return response()->json([
            'ok' => true,
            'message' => [
                'id' => $msg->id, 'dir' => 'out', 'peer' => $to,
                'body' => $msg->sms_body, 'ts' => $msg->created_at->timestamp, 'status' => 'queued',
            ],
        ]);
    }

    private function normalize(string $n): string
    {
        $n = trim($n);
        $plus = (strlen($n) && $n[0] === '+') ? '+' : '';

        return $plus.preg_replace('/[^0-9]/', '', $n);
    }
}
