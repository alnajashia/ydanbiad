<?php

namespace App\Features\SmsGateway\Presentation\Http\Controllers;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewaySetting;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Endpoints consumed by the "يد بيد SMS Sender" Android Flutter app.
 *
 * Protected by VerifySmsGatewayKey (X-SMS-GATEWAY-KEY).
 */
class SmsGatewayController extends Controller
{
    private const MAX_ATTEMPTS = 3;

    private const STUCK_SENDING_MINUTES = 2;

    /**
     * Heartbeat + fetch latest backend configuration (including SIM lock policy).
     */
    public function config(Request $request): JsonResponse
    {
        $setting = $this->touchHeartbeat($request);

        return response()->json([
            'ok' => true,
            'config' => $setting->toGatewayPayload(),
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * Atomically claim queued SMS messages for the Android device to send.
     * Also returns the latest config so SIM lock/selection updates take effect
     * immediately on the next poll without restarting the app.
     */
    public function pending(Request $request): JsonResponse
    {
        $data = $request->validate([
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'available_sims' => ['nullable', 'string', 'max:2000'],
        ]);

        $setting = $this->touchHeartbeat($request);
        $limit = (int) ($data['limit'] ?? 10);

        if (! $setting->enabled) {
            return response()->json([
                'config' => $setting->toGatewayPayload(),
                'messages' => [],
            ]);
        }

        $messages = DB::transaction(function () use ($limit): array {
            // Recover messages stuck in 'sending' (e.g. phone lost power/network)
            $cutoff = now()->subMinutes(self::STUCK_SENDING_MINUTES);

            SmsMessage::query()
                ->where('status', 'sending')
                ->where('updated_at', '<', $cutoff)
                ->where('attempts', '>=', self::MAX_ATTEMPTS)
                ->update([
                    'status' => 'failed',
                    'failed_at' => now(),
                    'error_message' => 'Timed out after max delivery attempts.',
                ]);

            SmsMessage::query()
                ->where('status', 'sending')
                ->where('updated_at', '<', $cutoff)
                ->where('attempts', '<', self::MAX_ATTEMPTS)
                ->update(['status' => 'queued']);

            $claimed = SmsMessage::query()
                ->where('status', 'queued')
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            if ($claimed->isEmpty()) {
                return [];
            }

            $ids = $claimed->pluck('id')->all();

            SmsMessage::query()
                ->whereIn('id', $ids)
                ->update([
                    'status' => 'sending',
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => now(),
                ]);

            return $claimed->map(fn (SmsMessage $m): array => [
                'id' => $m->id,
                'recipient_phone' => $m->recipient_phone,
                'body' => $m->body,
                'purpose' => $m->purpose,
                'attempts' => $m->attempts + 1,
                'created_at' => $m->created_at?->toIso8601String(),
            ])->all();
        });

        return response()->json([
            'config' => $setting->toGatewayPayload(),
            'messages' => $messages,
        ]);
    }

    /**
     * Report delivery outcome ('sent' or 'failed') for a claimed SMS message.
     */
    public function report(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(['sent', 'failed'])],
            'sim_slot' => ['nullable', 'integer', Rule::in([1, 2])],
            'error' => ['nullable', 'string', 'max:500'],
        ]);

        $message = SmsMessage::query()->findOrFail($id);

        if ($data['status'] === 'sent') {
            $message->update([
                'status' => 'sent',
                'sim_slot_used' => $data['sim_slot'] ?? null,
                'sent_at' => now(),
                'failed_at' => null,
                'error_message' => null,
            ]);
        } else {
            $canRetry = $message->attempts < self::MAX_ATTEMPTS;
            $message->update([
                'status' => $canRetry ? 'queued' : 'failed',
                'sim_slot_used' => $data['sim_slot'] ?? null,
                'failed_at' => $canRetry ? null : now(),
                'error_message' => $data['error'] ?? 'Failed to send via Android SIM.',
            ]);
        }

        return response()->json([
            'ok' => true,
            'id' => $message->id,
            'status' => $message->status,
        ]);
    }

    private function touchHeartbeat(Request $request): SmsGatewaySetting
    {
        $setting = SmsGatewaySetting::current();

        $updates = ['last_heartbeat_at' => now()];

        $deviceName = $request->input('device_name') ?? $request->header('X-Device-Name');
        if (is_string($deviceName) && trim($deviceName) !== '') {
            $updates['device_name'] = mb_substr(trim($deviceName), 0, 120);
        }

        $simsRaw = $request->input('available_sims');
        if (is_string($simsRaw) && $simsRaw !== '') {
            $decoded = json_decode($simsRaw, true);
            if (is_array($decoded)) {
                $updates['available_sims'] = $decoded;
            }
        } elseif (is_array($simsRaw)) {
            $updates['available_sims'] = $simsRaw;
        }

        $setting->update($updates);

        return $setting->refresh();
    }
}
