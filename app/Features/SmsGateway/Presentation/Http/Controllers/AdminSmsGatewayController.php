<?php

namespace App\Features\SmsGateway\Presentation\Http\Controllers;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewaySetting;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Presentation\Http\Rules\PhoneNumberRule;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Admin-only SMS Gateway management endpoints (used by ydan-biad-web).
 *
 * Lets the System Admin:
 *  - Choose preferred SIM slot (1 or 2)
 *  - Enable/disable `lock_sim_selection` to override & lock SIM choice on the phone app
 *  - Monitor phone gateway online status & detected SIM cards
 *  - Inspect queued/sent/failed SMS logs, retry failed rows, and queue test SMS
 *  - Manage every registered sender phone separately (multi-device):
 *    per-device enable/block/SIM/poll/delay, delete (tombstone), and
 *    a test message that only that device may claim
 */
class AdminSmsGatewayController extends Controller
{
    private function ensureAdmin(Request $request): void
    {
        if ($request->user()?->role !== UserRole::Admin) {
            abort(403, 'This action is unauthorized.');
        }
    }

    public function settings(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $setting = SmsGatewaySetting::current();

        $counts = SmsMessage::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $sentToday = SmsMessage::query()
            ->where('status', 'sent')
            ->where('sent_at', '>=', now()->startOfDay())
            ->count();

        $online = ! $setting->connection_blocked
            && $setting->last_heartbeat_at !== null
            && $setting->last_heartbeat_at->gt(now()->subSeconds(max(45, $setting->poll_interval_seconds * 4)));

        return response()->json([
            'settings' => [
                'enabled' => $setting->enabled,
                'connection_blocked' => $setting->connection_blocked,
                'preferred_sim_slot' => $setting->preferred_sim_slot,
                'lock_sim_selection' => $setting->lock_sim_selection,
                'poll_interval_seconds' => $setting->poll_interval_seconds,
                'send_delay_ms' => $setting->send_delay_ms,
                'device_name' => $setting->device_name,
                'available_sims' => $setting->available_sims ?? [],
                'last_heartbeat_at' => $setting->last_heartbeat_at?->toIso8601String(),
                'online' => $online,
                'gateway_key_configured' => (string) config('services.sms_gateway.key', '') !== '',
            ],
            'stats' => [
                'queued' => (int) ($counts['queued'] ?? 0),
                'sending' => (int) ($counts['sending'] ?? 0),
                'sent' => (int) ($counts['sent'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
                'sent_today' => $sentToday,
            ],
        ]);
    }

    /**
     * Lightweight revision probe for near-real-time admin updates.
     * The web page polls this small response and reloads the full
     * settings/log only when something actually changed.
     */
    public function live(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $setting = SmsGatewaySetting::current();
        $counts = SmsMessage::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');
        $latest = SmsMessage::query()
            ->latest('updated_at')
            ->latest('id')
            ->first(['id', 'status', 'updated_at']);
        $online = ! $setting->connection_blocked
            && $setting->last_heartbeat_at !== null
            && $setting->last_heartbeat_at->gt(now()->subSeconds(max(45, $setting->poll_interval_seconds * 4)));

        // Every device row (including deleted tombstones) feeds the
        // fingerprint, so a device registering, heartbeating, being
        // blocked/renamed/deleted, or a message changing device all
        // change the revision and the web page reloads.
        $devicesFingerprint = SmsGatewayDevice::withTrashed()
            ->orderBy('id')
            ->get([
                'id', 'name', 'enabled', 'connection_blocked',
                'preferred_sim_slot', 'lock_sim_selection',
                'poll_interval_seconds', 'send_delay_ms',
                'last_heartbeat_at', 'updated_at', 'deleted_at',
            ])
            ->map(fn (SmsGatewayDevice $device): array => [
                $device->id,
                $device->name,
                $device->enabled,
                $device->connection_blocked,
                $device->preferred_sim_slot,
                $device->lock_sim_selection,
                $device->poll_interval_seconds,
                $device->send_delay_ms,
                $device->last_heartbeat_at?->toIso8601String(),
                $device->isConnected() ? 'connected' : 'disconnected',
                $device->updated_at?->toIso8601String(),
                $device->deleted_at?->toIso8601String(),
            ])
            ->all();

        $revisionParts = [
            $setting->connection_blocked ? 'blocked' : 'allowed',
            $setting->updated_at?->toIso8601String(),
            $setting->last_heartbeat_at?->toIso8601String(),
            $online ? 'online' : 'offline',
            (int) ($counts['queued'] ?? 0),
            (int) ($counts['sending'] ?? 0),
            (int) ($counts['sent'] ?? 0),
            (int) ($counts['failed'] ?? 0),
            $latest?->id,
            $latest?->status,
            $latest?->updated_at?->toIso8601String(),
            json_encode($devicesFingerprint),
        ];

        return response()->json([
            'revision' => hash('sha256', implode('|', array_map(fn ($part) => (string) $part, $revisionParts))),
            'online' => $online,
            'server_time' => now()->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'connection_blocked' => ['sometimes', 'boolean'],
            'preferred_sim_slot' => ['sometimes', 'nullable', 'integer', Rule::in([1, 2])],
            'lock_sim_selection' => ['sometimes', 'boolean'],
            'poll_interval_seconds' => ['sometimes', 'integer', 'min:3', 'max:60'],
            'send_delay_ms' => ['sometimes', 'integer', 'min:500', 'max:10000'],
        ]);

        $setting = SmsGatewaySetting::current();

        // When locking SIM selection on the phone, ensure a concrete SIM slot (1 or 2) is set.
        $willLock = array_key_exists('lock_sim_selection', $data)
            ? (bool) $data['lock_sim_selection']
            : $setting->lock_sim_selection;

        $nextSlot = array_key_exists('preferred_sim_slot', $data)
            ? $data['preferred_sim_slot']
            : $setting->preferred_sim_slot;

        if ($willLock && $nextSlot === null) {
            $data['preferred_sim_slot'] = 1;
        }

        $setting->update($data);

        return $this->settings($request);
    }

    /**
     * All registered sender phones with per-device sent/failed counts.
     */
    public function devices(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $devices = SmsGatewayDevice::query()->orderBy('id')->get();

        return response()->json([
            'data' => $devices
                ->map(fn (SmsGatewayDevice $device): array => $this->devicePayloadWithCounts($device))
                ->all(),
        ]);
    }

    public function updateDevice(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'enabled' => ['sometimes', 'boolean'],
            'connection_blocked' => ['sometimes', 'boolean'],
            'preferred_sim_slot' => ['sometimes', 'nullable', 'integer', Rule::in([1, 2])],
            'lock_sim_selection' => ['sometimes', 'boolean'],
            'poll_interval_seconds' => ['sometimes', 'integer', 'min:3', 'max:60'],
            'send_delay_ms' => ['sometimes', 'integer', 'min:500', 'max:10000'],
        ]);

        $device = SmsGatewayDevice::query()->findOrFail($id);

        if (array_key_exists('name', $data)) {
            $data['name'] = trim((string) $data['name']);
            if ($data['name'] === '') {
                unset($data['name']);
            }
        }

        // Same rule as the global settings: locking SIM selection
        // requires a concrete slot.
        $willLock = array_key_exists('lock_sim_selection', $data)
            ? (bool) $data['lock_sim_selection']
            : $device->lock_sim_selection;

        $nextSlot = array_key_exists('preferred_sim_slot', $data)
            ? $data['preferred_sim_slot']
            : $device->preferred_sim_slot;

        if ($willLock && $nextSlot === null) {
            $data['preferred_sim_slot'] = 1;
        }

        $device->update($data);

        return response()->json([
            'message' => 'تم حفظ إعدادات الجهاز.',
            'device' => $this->devicePayloadWithCounts($device->refresh()),
        ]);
    }

    /**
     * Delete a device: soft-delete tombstone + connection blocked, so
     * the same phone can never re-register. Its still-queued/sending
     * messages are released back to the shared queue instead of being
     * stranded on a device that will never come back.
     */
    public function destroyDevice(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $device = SmsGatewayDevice::query()->findOrFail($id);

        DB::transaction(function () use ($device): void {
            SmsMessage::query()
                ->where('gateway_device_id', $device->id)
                ->where('status', 'sending')
                ->update(['gateway_device_id' => null, 'status' => 'queued']);

            SmsMessage::query()
                ->where('gateway_device_id', $device->id)
                ->where('status', 'queued')
                ->update(['gateway_device_id' => null]);

            $device->update(['connection_blocked' => true]);
            $device->delete();
        });

        return response()->json([
            'ok' => true,
            'message' => 'تم حذف الجهاز، ولن يتمكن من الاتصال مجدداً.',
        ]);
    }

    /**
     * Queue a test SMS that ONLY this device may claim.
     */
    public function sendDeviceTest(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'phone' => ['required', 'string', new PhoneNumberRule],
            'body' => ['nullable', 'string', 'max:320'],
        ]);

        $device = SmsGatewayDevice::query()->findOrFail($id);

        if (SmsGatewaySetting::current()->connection_blocked || $device->connection_blocked) {
            return response()->json([
                'message' => 'الاتصال بهذا الجهاز موقوف من مدير النظام، فعّله أولاً ثم أرسل الرسالة التجريبية.',
            ], 409);
        }

        $phone = PhoneNumber::normalize($data['phone']);
        $body = trim((string) ($data['body'] ?? ''));
        if ($body === '') {
            $body = 'رسالة تجريبية من بوابة يد بيد SMS Sender — الربط يعمل بنجاح.';
        }

        $msg = SmsMessage::query()->create([
            'recipient_phone' => $phone,
            'body' => $body,
            'purpose' => 'gateway_test',
            'user_id' => $request->user()->id,
            'gateway_device_id' => $device->id,
            'status' => 'queued',
            'attempts' => 0,
        ]);

        return response()->json([
            'message' => 'تمت إضافة الرسالة التجريبية إلى طابور هذا الجهاز.',
            'sms' => $msg,
        ], 201);
    }

    public function messages(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $status = $request->query('status');
        $perPage = min(max((int) $request->query('per_page', 25), 5), 100);

        $query = SmsMessage::query()->with('gatewayDevice')->latest('id');
        if (is_string($status) && in_array($status, ['queued', 'sending', 'sent', 'failed'], true)) {
            $query->where('status', $status);
        }

        $page = $query->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(function (SmsMessage $message): array {
                $row = $message->toArray();
                // Name of the phone this message is assigned to / was
                // sent by (kept even after that device is deleted).
                $row['device_name'] = $message->gatewayDevice?->name;
                $row['gateway_device'] = $message->gatewayDevice === null ? null : [
                    'id' => $message->gatewayDevice->id,
                    'name' => $message->gatewayDevice->name,
                ];

                return $row;
            })->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function sendTest(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'phone' => ['required', 'string', new PhoneNumberRule],
            'body' => ['nullable', 'string', 'max:320'],
        ]);

        if (SmsGatewaySetting::current()->connection_blocked) {
            return response()->json([
                'message' => 'الاتصال بالتطبيق موقوف من مدير النظام، فعّله أولاً ثم أرسل الرسالة التجريبية.',
            ], 409);
        }

        $phone = PhoneNumber::normalize($data['phone']);
        $body = trim((string) ($data['body'] ?? ''));
        if ($body === '') {
            $body = 'رسالة تجريبية من بوابة يد بيد SMS Sender — الربط يعمل بنجاح.';
        }

        $msg = SmsMessage::query()->create([
            'recipient_phone' => $phone,
            'body' => $body,
            'purpose' => 'gateway_test',
            'user_id' => $request->user()->id,
            'status' => 'queued',
            'attempts' => 0,
        ]);

        return response()->json([
            'message' => 'تمت إضافة الرسالة التجريبية إلى طابور الإرسال.',
            'sms' => $msg,
        ], 201);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $msg = SmsMessage::query()->findOrFail($id);
        $msg->update([
            'status' => 'queued',
            'attempts' => 0,
            'failed_at' => null,
            'error_message' => null,
        ]);

        return response()->json([
            'message' => 'تمت إعادة الرسالة إلى طابور الإرسال.',
            'sms' => $msg->refresh(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function devicePayloadWithCounts(SmsGatewayDevice $device): array
    {
        $counts = SmsMessage::query()
            ->where('gateway_device_id', $device->id)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        return array_merge($device->toDevicePayload(), [
            'sent_count' => (int) ($counts['sent'] ?? 0),
            'failed_count' => (int) ($counts['failed'] ?? 0),
        ]);
    }
}
