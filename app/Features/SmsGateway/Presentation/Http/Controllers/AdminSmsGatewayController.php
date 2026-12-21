<?php

namespace App\Features\SmsGateway\Presentation\Http\Controllers;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewaySetting;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Presentation\Http\Rules\PhoneNumberRule;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
 *    per-device enable/block/SIM/poll/delay, permanent delete, and
 *    a test message that only that device may claim
 *  - Device accounts: the admin creates an account (username +
 *    password) per sender phone, chooses auto-allow after login or
 *    blocked until allowed here, edits its settings, resets its
 *    password or phone binding, and approves/revokes its right to
 *    send. Passwords are hashed and never returned.
 */
class AdminSmsGatewayController extends Controller
{
    public function __construct(private readonly PermissionService $permissions) {}

    /**
     * SMS controls are part of إدارة الإعدادات: admin role AND the
     * settings.manage permission effectively held. An admin explicitly
     * denied settings.manage is blocked here too (defense in depth
     * behind the route middleware, on every action).
     */
    private function ensureAdmin(Request $request): void
    {
        if ($request->user()?->role !== UserRole::Admin
            || ! $this->permissions->has($request->user(), 'settings.manage')) {
            abort(403, __('errors.unauthorized'));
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

        // Online = at least one sender device is connected right now.
        // The legacy global connection_blocked flag is retired and
        // must not make the panel (or any device) look stopped.
        $online = SmsGatewayDevice::query()->get()
            ->contains(fn (SmsGatewayDevice $device): bool => $device->isConnected());

        return response()->json([
            'settings' => [
                'enabled' => true,
                'connection_blocked' => false,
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
        $online = SmsGatewayDevice::query()->get()
            ->contains(fn (SmsGatewayDevice $device): bool => $device->isConnected());

        // Every device row feeds the fingerprint, so a device
        // registering, heartbeating, being blocked/renamed/deleted,
        // or a message changing device all change the revision and
        // the web page reloads. Deletion is permanent, so a deleted
        // device simply disappears from this list.
        $devicesFingerprint = SmsGatewayDevice::query()
            ->orderBy('id')
            ->get([
                'id', 'name', 'enabled', 'connection_blocked',
                'preferred_sim_slot', 'lock_sim_selection',
                'poll_interval_seconds', 'send_delay_ms',
                'last_heartbeat_at', 'updated_at',
                'username', 'auto_allow', 'approved_at', 'approved_by',
                'device_token_hash', 'last_login_at',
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
                // Account/login/approval changes (an account being
                // created or edited, a phone logging in, being
                // allowed/revoked, or its token rotating at login)
                // must refresh the admin page too. The token itself
                // never leaves the server — only a hash of its hash
                // feeds this fingerprint, which is hashed again.
                $device->username,
                $device->auto_allow,
                $device->approvalStatus(),
                $device->approved_at?->toIso8601String(),
                $device->approved_by,
                $device->last_login_at?->toIso8601String(),
                $device->device_token_hash === null
                    ? null
                    : hash('sha256', $device->device_token_hash),
            ])
            ->all();

        $revisionParts = [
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

        // Global enabled/connection_blocked are retired: control is
        // per device account only. Accept the fields for old clients
        // but never store or apply them, so nothing can re-arm a
        // global stop that no screen can lift.
        unset($data['enabled'], $data['connection_blocked']);

        $setting->update($data);

        return $this->settings($request);
    }

    /**
     * All sender device accounts with per-device sent/failed counts.
     * The model name is null until the phone logs in; the password
     * is never included (only has_password).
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

    /**
     * Create a device account: username + password the admin hands
     * to the person holding the sender phone, plus the connection
     * choice — auto_allow lets the device send as soon as it logs
     * in; without it the device stays pending/blocked after login
     * until the admin allows it. Settings default from the global
     * gateway settings when omitted. The phone model name stays
     * empty until the first login extracts it.
     */
    public function storeDevice(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $data = $request->validate([
            'username' => ['required', 'string', 'min:3', 'max:64', 'regex:/^[\p{L}\p{N}._-]+$/u', Rule::unique('sms_gateway_devices', 'username')],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'auto_allow' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
            'connection_blocked' => ['sometimes', 'boolean'],
            'preferred_sim_slot' => ['sometimes', 'nullable', 'integer', Rule::in([1, 2])],
            'lock_sim_selection' => ['sometimes', 'boolean'],
            'poll_interval_seconds' => ['sometimes', 'integer', 'min:3', 'max:60'],
            'send_delay_ms' => ['sometimes', 'integer', 'min:500', 'max:10000'],
        ]);

        $global = SmsGatewaySetting::current();

        $device = SmsGatewayDevice::query()->create([
            'username' => mb_strtolower(trim($data['username'])),
            'password_hash' => Hash::make($data['password']),
            'auto_allow' => $data['auto_allow'] ?? false,
            'device_uuid' => null,
            'name' => null,
            'enabled' => $data['enabled'] ?? true,
            'connection_blocked' => $data['connection_blocked'] ?? false,
            'preferred_sim_slot' => $data['preferred_sim_slot'] ?? $global->preferred_sim_slot,
            'lock_sim_selection' => $data['lock_sim_selection'] ?? $global->lock_sim_selection,
            'poll_interval_seconds' => $data['poll_interval_seconds'] ?? $global->poll_interval_seconds,
            'send_delay_ms' => $data['send_delay_ms'] ?? $global->send_delay_ms,
        ]);

        return response()->json([
            'message' => 'تم إنشاء حساب الجهاز، سلّم اسم المستخدم وكلمة المرور لصاحب الهاتف.',
            'device' => $this->devicePayloadWithCounts($device->refresh()),
        ], 201);
    }

    /**
     * Edit a device account and its settings: username, optional
     * password reset, auto_allow, enable/block, SIM/poll/delay.
     * Switching auto_allow on for a device that already logged in
     * allows it immediately. reset_binding clears the bound phone
     * (UUID, model name, token, approval) so a replacement phone
     * can log in with the same account. The model name itself is
     * extracted at login and is not editable here.
     */
    public function updateDevice(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $device = SmsGatewayDevice::query()->findOrFail($id);

        $data = $request->validate([
            'username' => ['sometimes', 'string', 'min:3', 'max:64', 'regex:/^[\p{L}\p{N}._-]+$/u', Rule::unique('sms_gateway_devices', 'username')->ignore($device->id)],
            'password' => ['sometimes', 'nullable', 'string', 'min:8', 'max:255'],
            'auto_allow' => ['sometimes', 'boolean'],
            'reset_binding' => ['sometimes', 'boolean'],
            'enabled' => ['sometimes', 'boolean'],
            'connection_blocked' => ['sometimes', 'boolean'],
            'preferred_sim_slot' => ['sometimes', 'nullable', 'integer', Rule::in([1, 2])],
            'lock_sim_selection' => ['sometimes', 'boolean'],
            'poll_interval_seconds' => ['sometimes', 'integer', 'min:3', 'max:60'],
            'send_delay_ms' => ['sometimes', 'integer', 'min:500', 'max:10000'],
        ]);

        $resetBinding = (bool) ($data['reset_binding'] ?? false);
        unset($data['reset_binding']);

        if (array_key_exists('username', $data)) {
            $data['username'] = mb_strtolower(trim($data['username']));
        }

        if (array_key_exists('password', $data)) {
            if ($data['password'] === null || $data['password'] === '') {
                unset($data['password']);
            } else {
                $data['password_hash'] = Hash::make($data['password']);
                unset($data['password']);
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

        if ($resetBinding) {
            $device->update([
                'device_uuid' => null,
                'name' => null,
                'available_sims' => null,
                'app_version' => null,
                'platform' => null,
                'last_heartbeat_at' => null,
                'device_token_hash' => null,
                'approved_at' => null,
                'approved_by' => null,
            ]);
        } elseif (($data['auto_allow'] ?? false) && $device->last_login_at !== null && ! $device->isApproved()) {
            // Admin switched auto-allow on for a phone that already
            // logged in and is waiting: allow it right now.
            $device->update([
                'approved_at' => now(),
                'approved_by' => $request->user()->id,
            ]);
        }

        return response()->json([
            'message' => 'تم حفظ إعدادات الجهاز.',
            'device' => $this->devicePayloadWithCounts($device->refresh()),
        ]);
    }

    /**
     * Delete a device account permanently: the row is removed
     * entirely (no soft-delete tombstone), so its username and
     * bound phone UUID are freed and the admin can immediately
     * create a new account with the same username.
     *
     * Message history is preserved safely: sent/failed messages
     * keep a snapshot of the device name (`gateway_device_name`)
     * while their gateway_device_id is nulled by the FK, and
     * still-queued/sending messages are released back to the
     * shared queue instead of being stranded on a device that no
     * longer exists.
     */
    public function destroyDevice(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $device = SmsGatewayDevice::query()->findOrFail($id);

        DB::transaction(function () use ($device): void {
            // History: remember which phone sent/failed these, even
            // though the device row itself is about to disappear.
            SmsMessage::query()
                ->where('gateway_device_id', $device->id)
                ->whereIn('status', ['sent', 'failed'])
                ->update([
                    'gateway_device_name' => $device->name ?? $device->username,
                ]);

            SmsMessage::query()
                ->where('gateway_device_id', $device->id)
                ->where('status', 'sending')
                ->update([
                    'gateway_device_id' => null,
                    'gateway_device_name' => null,
                    'status' => 'queued',
                ]);

            SmsMessage::query()
                ->where('gateway_device_id', $device->id)
                ->where('status', 'queued')
                ->update([
                    'gateway_device_id' => null,
                    'gateway_device_name' => null,
                ]);

            // Permanent delete. The sms_messages FK is nullOnDelete,
            // so remaining history rows keep their snapshot name
            // with a null gateway_device_id.
            $device->delete();
        });

        return response()->json([
            'ok' => true,
            'message' => 'تم حذف الجهاز نهائياً، ويمكنك إنشاء حساب جديد بنفس اسم المستخدم.',
        ]);
    }

    /**
     * Allow this device to connect and send: stamps the approval
     * and lifts any connection block. Works before or after the
     * phone's first login.
     */
    public function approveDevice(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $device = SmsGatewayDevice::query()->findOrFail($id);

        $device->update([
            'approved_at' => now(),
            'approved_by' => $request->user()->id,
            'connection_blocked' => false,
        ]);

        return response()->json([
            'message' => 'تم السماح للجهاز بالاتصال والإرسال.',
            'device' => $this->devicePayloadWithCounts($device->refresh()),
        ]);
    }

    /**
     * Block this device from sending until the admin changes its
     * settings: clears the approval and the device token and
     * switches auto_allow off, so even a fresh login lands back in
     * pending approval instead of sending.
     */
    public function revokeDevice(Request $request, int $id): JsonResponse
    {
        $this->ensureAdmin($request);

        $device = SmsGatewayDevice::query()->findOrFail($id);

        $device->update([
            'approved_at' => null,
            'approved_by' => null,
            'device_token_hash' => null,
            'auto_allow' => false,
        ]);

        return response()->json([
            'message' => 'تم إيقاف الجهاز، ولن يرسل حتى يسمح له مدير النظام مجدداً.',
            'device' => $this->devicePayloadWithCounts($device->refresh()),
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
            'body' => ['required', 'string', 'max:320'],
        ]);

        $device = SmsGatewayDevice::query()->findOrFail($id);

        if ($device->connection_blocked) {
            return response()->json([
                'message' => 'الاتصال بهذا الجهاز موقوف من مدير النظام، فعّله أولاً ثم أرسل الرسالة التجريبية.',
            ], 409);
        }

        if (! $device->isApproved()) {
            return response()->json([
                'message' => 'هذا الجهاز غير مسموح له بالإرسال بعد، يجب تسجيل الدخول بحسابه والسماح له أولاً ثم إرسال الرسالة التجريبية.',
                'code' => 'device_pending_approval',
            ], 409);
        }

        $phone = PhoneNumber::normalize($data['phone']);
        // The admin writes the test text himself; never substitute
        // an automatic message for an empty one.
        $body = trim($data['body']);
        if ($body === '') {
            return response()->json([
                'message' => 'اكتب نص الرسالة التجريبية أولاً.',
                'errors' => ['body' => ['اكتب نص الرسالة التجريبية أولاً.']],
            ], 422);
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

        // Separate per-device message table: filter the log to one
        // sender device account.
        $deviceId = $request->query('gateway_device_id');
        if (is_numeric($deviceId)) {
            $query->where('gateway_device_id', (int) $deviceId);
        }

        $page = $query->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(function (SmsMessage $message): array {
                $row = $message->toArray();
                // Name of the phone this message is assigned to / was
                // sent by. Devices are deleted permanently, so after
                // deletion the snapshot name taken at delete time is
                // what keeps the history readable.
                $row['device_name'] = $message->gatewayDevice?->name
                    ?? $message->gateway_device_name;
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
            'body' => ['required', 'string', 'max:320'],
        ]);

        $phone = PhoneNumber::normalize($data['phone']);
        // The admin writes the test text himself; never substitute
        // an automatic message for an empty one.
        $body = trim($data['body']);
        if ($body === '') {
            return response()->json([
                'message' => 'اكتب نص الرسالة التجريبية أولاً.',
                'errors' => ['body' => ['اكتب نص الرسالة التجريبية أولاً.']],
            ], 422);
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
