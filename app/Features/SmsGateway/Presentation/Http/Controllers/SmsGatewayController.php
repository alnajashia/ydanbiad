<?php

namespace App\Features\SmsGateway\Presentation\Http\Controllers;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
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
 *
 * Multi-device: the app also sends X-SMS-DEVICE-ID (a stable UUID it
 * generates once) and registers via POST /devices/register. Each
 * device then has its own settings, heartbeat and claim scope: it may
 * claim unassigned messages plus messages pre-assigned to it (admin
 * test messages), never another device's messages.
 *
 * Requests WITHOUT the device header keep the exact legacy behaviour
 * (global settings/heartbeat) so already-installed app versions keep
 * working; they only claim unassigned messages, so a message assigned
 * to a specific device is never taken by a legacy phone.
 */
class SmsGatewayController extends Controller
{
    private const MAX_ATTEMPTS = 3;

    private const STUCK_SENDING_MINUTES = 2;

    private const DEFAULT_DEVICE_NAME = 'جهاز إرسال الرسائل';

    /**
     * Register (or re-register) this phone as a gateway device.
     *
     * First contact auto-creates the device with defaults copied from
     * the global settings; later calls refresh name/SIMs/version and
     * the heartbeat. A device the admin deleted can never register
     * again (403 device_deleted), and a blocked device is refused as
     * if it did not exist (403 connection_blocked) — in both cases the
     * heartbeat is NOT updated.
     */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'device_uuid' => ['required', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:120'],
            'available_sims' => ['nullable'],
            'app_version' => ['nullable', 'string', 'max:50'],
            'platform' => ['nullable', 'string', 'max:50'],
        ]);

        $global = SmsGatewaySetting::current();
        $device = SmsGatewayDevice::withTrashed()
            ->where('device_uuid', $data['device_uuid'])
            ->first();

        if ($device !== null && $device->trashed()) {
            return $this->deviceDeletedResponse();
        }

        if ($device !== null && $device->connection_blocked) {
            return $this->connectionBlockedResponse();
        }

        if ($device === null) {
            $device = new SmsGatewayDevice([
                'device_uuid' => $data['device_uuid'],
                'name' => self::DEFAULT_DEVICE_NAME,
                'enabled' => true,
                'connection_blocked' => false,
                'preferred_sim_slot' => $global->preferred_sim_slot,
                'lock_sim_selection' => $global->lock_sim_selection,
                'poll_interval_seconds' => $global->poll_interval_seconds,
                'send_delay_ms' => $global->send_delay_ms,
            ]);
        }

        $name = trim((string) ($data['name'] ?? ''));
        if ($name !== '') {
            $device->name = mb_substr($name, 0, 120);
        }

        $sims = $this->normalizeSims($data['available_sims'] ?? null);
        if ($sims !== null) {
            $device->available_sims = $sims;
        }

        if (! empty($data['app_version'])) {
            $device->app_version = $data['app_version'];
        }

        if (! empty($data['platform'])) {
            $device->platform = $data['platform'];
        }

        $device->last_heartbeat_at = now();
        $device->save();

        $this->touchLegacyHeartbeat($request, $device);

        $settings = $device->effectiveSettings($global);

        return response()->json([
            'ok' => true,
            'device' => $device->refresh()->toDevicePayload(),
            'settings' => $settings,
            'config' => $settings,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * Heartbeat + fetch latest backend configuration (including SIM lock policy).
     */
    public function config(Request $request): JsonResponse
    {
        [$device, $error] = $this->resolveDevice($request);
        if ($error !== null) {
            return $error;
        }

        $setting = $this->touchHeartbeat($request, $device);
        $payload = $device?->effectiveSettings($setting) ?? $setting->toGatewayPayload();

        return response()->json([
            'ok' => true,
            'config' => $payload,
            'settings' => $payload,
            'device' => $device?->refresh()->toDevicePayload(),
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
            'available_sims' => ['nullable'],
        ]);

        [$device, $error] = $this->resolveDevice($request);
        if ($error !== null) {
            return $error;
        }

        $setting = $this->touchHeartbeat($request, $device);
        $limit = (int) ($data['limit'] ?? 10);
        $payload = $device?->effectiveSettings($setting) ?? $setting->toGatewayPayload();

        if (! $payload['enabled']) {
            return response()->json([
                'config' => $payload,
                'settings' => $payload,
                'device' => $device?->refresh()->toDevicePayload(),
                'messages' => [],
            ]);
        }

        $deviceId = $device?->id;

        $messages = DB::transaction(function () use ($limit, $deviceId): array {
            // Recover messages stuck in 'sending' (e.g. phone lost power/network).
            // Scoped to this device's claim scope so one phone never
            // resurrects (or steals) another phone's in-flight message.
            $cutoff = now()->subMinutes(self::STUCK_SENDING_MINUTES);

            $this->scopeToDevice(
                SmsMessage::query()
                    ->where('status', 'sending')
                    ->where('updated_at', '<', $cutoff)
                    ->where('attempts', '>=', self::MAX_ATTEMPTS),
                $deviceId,
            )->update([
                'status' => 'failed',
                'failed_at' => now(),
                'error_message' => 'Timed out after max delivery attempts.',
            ]);

            $this->scopeToDevice(
                SmsMessage::query()
                    ->where('status', 'sending')
                    ->where('updated_at', '<', $cutoff)
                    ->where('attempts', '<', self::MAX_ATTEMPTS),
                $deviceId,
            )->update(['status' => 'queued']);

            $claimQuery = $this->scopeToDevice(
                SmsMessage::query()->where('status', 'queued'),
                $deviceId,
            );

            if ($deviceId !== null) {
                // Messages pre-assigned to this device (admin tests)
                // go first, then the shared unassigned queue.
                $claimQuery->orderByRaw(
                    'CASE WHEN gateway_device_id = ? THEN 0 ELSE 1 END',
                    [$deviceId],
                );
            }

            $claimed = $claimQuery
                ->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->get();

            if ($claimed->isEmpty()) {
                return [];
            }

            $ids = $claimed->pluck('id')->all();

            $update = [
                'status' => 'sending',
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ];

            if ($deviceId !== null) {
                $update['gateway_device_id'] = $deviceId;
            }

            SmsMessage::query()->whereIn('id', $ids)->update($update);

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
            'config' => $payload,
            'settings' => $payload,
            'device' => $device?->refresh()->toDevicePayload(),
            'messages' => $messages,
        ]);
    }

    /**
     * Report delivery outcome ('sent' or 'failed') for a claimed SMS message.
     * A device may only report messages claimed by / assigned to itself.
     */
    public function report(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'string', Rule::in(['sent', 'failed'])],
            'sim_slot' => ['nullable', 'integer', Rule::in([1, 2])],
            'error' => ['nullable', 'string', 'max:500'],
        ]);

        [$device, $error] = $this->resolveDevice($request);
        if ($error !== null) {
            return $error;
        }

        $message = SmsMessage::query()->findOrFail($id);

        if ($device !== null && $message->gateway_device_id !== $device->id) {
            return response()->json([
                'message' => 'هذه الرسالة ليست مسندة إلى هذا الجهاز.',
                'code' => 'device_mismatch',
            ], 403);
        }

        if ($device !== null) {
            $this->touchHeartbeat($request, $device);
        }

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

    /**
     * Resolve the X-SMS-DEVICE-ID header to a device.
     *
     * Returns [device, error]: [null, null] for legacy requests with
     * no header, [device, null] on success (auto-registering a
     * minimal device row for a previously unseen UUID), or
     * [null, JsonResponse] for a deleted/blocked device.
     *
     * @return array{0: ?SmsGatewayDevice, 1: ?JsonResponse}
     */
    private function resolveDevice(Request $request): array
    {
        $uuid = trim((string) ($request->header('X-SMS-DEVICE-ID') ?? ''));

        if ($uuid === '') {
            return [null, null];
        }

        $device = SmsGatewayDevice::withTrashed()
            ->where('device_uuid', mb_substr($uuid, 0, 64))
            ->first();

        if ($device !== null && $device->trashed()) {
            return [null, $this->deviceDeletedResponse()];
        }

        if ($device !== null && $device->connection_blocked) {
            return [null, $this->connectionBlockedResponse()];
        }

        if ($device === null) {
            $global = SmsGatewaySetting::current();

            $name = trim((string) ($request->input('device_name') ?? $request->header('X-Device-Name') ?? ''));

            $device = SmsGatewayDevice::query()->create([
                'device_uuid' => mb_substr($uuid, 0, 64),
                'name' => $name !== '' ? mb_substr($name, 0, 120) : self::DEFAULT_DEVICE_NAME,
                'enabled' => true,
                'connection_blocked' => false,
                'preferred_sim_slot' => $global->preferred_sim_slot,
                'lock_sim_selection' => $global->lock_sim_selection,
                'poll_interval_seconds' => $global->poll_interval_seconds,
                'send_delay_ms' => $global->send_delay_ms,
                'available_sims' => $this->normalizeSims($request->input('available_sims')),
                'last_heartbeat_at' => now(),
            ]);
        }

        return [$device, null];
    }

    /**
     * Limit a message query to what this caller may touch: a device
     * sees unassigned messages plus its own; a legacy caller (no
     * device) sees only unassigned messages.
     */
    private function scopeToDevice($query, ?int $deviceId)
    {
        if ($deviceId === null) {
            return $query->whereNull('gateway_device_id');
        }

        return $query->where(function ($inner) use ($deviceId): void {
            $inner->whereNull('gateway_device_id')
                ->orWhere('gateway_device_id', $deviceId);
        });
    }

    private function deviceDeletedResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'حذف مدير النظام هذا الجهاز، ولا يمكنه الاتصال مجدداً.',
            'code' => 'device_deleted',
        ], 403);
    }

    private function connectionBlockedResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'أوقف مدير النظام الاتصال بهذا التطبيق.',
            'code' => 'connection_blocked',
        ], 403);
    }

    /**
     * Accept available_sims as a JSON array (new app) or a JSON string
     * (current app). Returns null when nothing usable was sent.
     */
    private function normalizeSims(mixed $raw): ?array
    {
        if (is_array($raw)) {
            return $raw;
        }

        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }

    /**
     * Update this device's heartbeat (and SIM list when sent) plus the
     * legacy global fields, so the existing admin online indicator —
     * which reads the global row — keeps reflecting "some phone is
     * alive" exactly as before. The device name is only set at
     * register time so an admin rename is never overwritten by polls.
     */
    private function touchHeartbeat(Request $request, ?SmsGatewayDevice $device): SmsGatewaySetting
    {
        if ($device !== null) {
            $updates = ['last_heartbeat_at' => now()];

            $sims = $this->normalizeSims($request->input('available_sims'));
            if ($sims !== null) {
                $updates['available_sims'] = $sims;
            }

            $device->update($updates);
        }

        return $this->touchLegacyHeartbeat($request, $device);
    }

    private function touchLegacyHeartbeat(Request $request, ?SmsGatewayDevice $device): SmsGatewaySetting
    {
        $setting = SmsGatewaySetting::current();

        $updates = ['last_heartbeat_at' => now()];

        $deviceName = $request->input('device_name')
            ?? $request->input('name')
            ?? $request->header('X-Device-Name')
            ?? $device?->name;
        if (is_string($deviceName) && trim($deviceName) !== '') {
            $updates['device_name'] = mb_substr(trim($deviceName), 0, 120);
        }

        $sims = $this->normalizeSims($request->input('available_sims')) ?? $device?->available_sims;
        if (is_array($sims)) {
            $updates['available_sims'] = $sims;
        }

        $setting->update($updates);

        return $setting->refresh();
    }
}
