<?php

namespace App\Features\SmsGateway\Presentation\Http\Controllers;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewaySetting;
use App\Features\Users\Application\Services\AuthRateLimiter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
 * Device accounts: the admin creates an account (username +
 * password) for each sender phone in the panel and hands the
 * credentials to its holder. On first open the app logs in via
 * POST /devices/login; that binds the phone UUID to the account,
 * stores the real phone model as the device name, and issues a
 * random device token (only its hash is stored). The device may
 * send only once allowed — automatically at login when the admin
 * chose auto_allow at creation, otherwise after the admin approves
 * it in device management. Config/pending/report require the bound
 * UUID + X-SMS-DEVICE-TOKEN + approval.
 *
 * Legacy requests WITHOUT the device header/token, and unknown
 * UUIDs, are refused with 403 device_login_required: the shared
 * gateway key alone no longer claims messages, and registering no
 * longer auto-creates a usable device.
 */
class SmsGatewayController extends Controller
{
    public function __construct(
        private readonly AuthRateLimiter $rateLimiter,
    ) {}

    private const MAX_ATTEMPTS = 3;

    private const STUCK_SENDING_MINUTES = 2;



    /**
     * Status check for an already-bound phone.
     *
     * Registering no longer auto-creates a usable device: an unknown
     * UUID is refused with 403 device_login_required (the phone must
     * log in with the device account the admin created). For a bound
     * device this refreshes heartbeat/SIMs/version and returns its
     * status and effective settings — enabled = false until the
     * device is allowed, so this endpoint never enables sending.
     * The real model name is only set at login, never here.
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

        $device = $this->findDevice($data['device_uuid']);
        if ($device === null) {
            return $this->loginRequiredResponse();
        }

        if ($device->connection_blocked) {
            return $this->connectionBlockedResponse();
        }

        $global = SmsGatewaySetting::current();
        $device = $this->refreshDeviceProfile($device, $data, false);
        $this->touchLegacyHeartbeat($request, $device);

        $settings = $device->effectiveSettings($global);

        return response()->json([
            'ok' => true,
            'status' => $device->approvalStatus(),
            'device' => $device->refresh()->toDevicePayload(),
            'settings' => $settings,
            'config' => $settings,
            'server_time' => now()->toIso8601String(),
        ]);
    }

    /**
     * Log in with the device account the admin created.
     *
     * Wrong username or wrong password get one vague 401
     * invalid_credentials (a permanently deleted account is simply
     * gone, so it lands here too). With correct credentials: a
     * connection-blocked device is refused (403
     * connection_blocked), and a phone whose
     * UUID differs from the bound one is refused (403
     * device_mismatch — the admin must reset the binding for a
     * replacement phone). The first login binds the UUID and stores
     * the real phone model sent as `name`.
     *
     * Every login issues a fresh random device token (plaintext
     * returned once; only its hash stored, any older token dies).
     * If the admin chose auto_allow for this account, the device is
     * allowed immediately (status approved, sending on). Otherwise
     * it stays pending_approval — settings enabled = false — until
     * the admin approves it or switches auto_allow on; an approval
     * the admin already gave is kept across logins.
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string', 'max:255'],
            'device_uuid' => ['required', 'string', 'max:64'],
            'name' => ['nullable', 'string', 'max:120'],
            'available_sims' => ['nullable'],
            'app_version' => ['nullable', 'string', 'max:50'],
            'platform' => ['nullable', 'string', 'max:50'],
        ]);

        $username = mb_strtolower(trim($data['username']));

        // Per username only: failed logins block this one device
        // account for a fixed duration (exact wait in the 429);
        // other devices on the same network are unaffected.
        // Form-validation errors above never count.
        $blocked = $this->rateLimiter->blocked(
            'sms-login', $username, AuthRateLimiter::SMS_LOGIN_MAX_FAILURES, 'تسجيل الدخول', $request->ip(),
        );
        if ($blocked !== null) {
            return $blocked;
        }

        $device = SmsGatewayDevice::query()
            ->where('username', $username)
            ->first();

        if ($device === null
            || $device->password_hash === null
            || ! Hash::check($data['password'], $device->password_hash)) {
            $this->rateLimiter->recordFailure(
                'sms-login', $username, AuthRateLimiter::SMS_LOGIN_WINDOW_SECONDS, $request->ip(),
            );

            return response()->json([
                'message' => 'اسم المستخدم أو كلمة المرور غير صحيحة.',
                'code' => 'invalid_credentials',
            ], 401);
        }
        $this->rateLimiter->clear('sms-login', $username);

        if ($device->connection_blocked) {
            return $this->connectionBlockedResponse();
        }

        $uuid = mb_substr(trim($data['device_uuid']), 0, 64);

        if ($device->device_uuid !== null && $device->device_uuid !== $uuid) {
            return $this->deviceMismatchResponse();
        }

        if ($device->device_uuid === null) {
            // Another row (e.g. a legacy auto-registered device)
            // already holds this phone's UUID: the admin must delete
            // that row or reset its binding before this account can
            // bind the phone.
            $holder = $this->findDevice($uuid);
            if ($holder !== null && $holder->id !== $device->id) {
                return $this->deviceMismatchResponse();
            }

            $device->device_uuid = $uuid;
        }

        $global = SmsGatewaySetting::current();
        $device = $this->refreshDeviceProfile($device, $data, true);
        $device->last_login_at = now();

        if ($device->auto_allow && ! $device->isApproved()) {
            $device->approved_at = now();
            $device->approved_by = null;
        }

        $device->save();

        $token = $device->issueDeviceToken();
        $this->touchLegacyHeartbeat($request, $device);

        $settings = $device->effectiveSettings($global);

        return response()->json([
            'ok' => true,
            'status' => $device->approvalStatus(),
            'device' => $device->refresh()->toDevicePayload(),
            'settings' => $settings,
            'config' => $settings,
            'device_token' => $token,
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
            'status' => $device?->approvalStatus(),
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
     * Resolve the X-SMS-DEVICE-ID + X-SMS-DEVICE-TOKEN headers to an
     * approved device allowed to use the gateway right now.
     *
     * Returns [device, null] on success or [null, JsonResponse]:
     *  - no device header (legacy app), unknown UUID, a legacy
     *    device with no account, or a missing/wrong token:
     *    403 device_login_required (the phone must log in with its
     *    device account first; nothing is auto-created here);
     *  - logged in but not yet allowed by the admin:
     *    403 device_pending_approval;
     *  - blocked device: the existing 403 code. A permanently
     *    deleted device no longer exists, so its old token/UUID
     *    get device_login_required above.
     *
     * @return array{0: ?SmsGatewayDevice, 1: ?JsonResponse}
     */
    private function resolveDevice(Request $request): array
    {
        $uuid = trim((string) ($request->header('X-SMS-DEVICE-ID') ?? ''));

        if ($uuid === '') {
            return [null, $this->loginRequiredResponse()];
        }

        $device = $this->findDevice($uuid);

        if ($device === null) {
            return [null, $this->loginRequiredResponse()];
        }

        if ($device->connection_blocked) {
            return [null, $this->connectionBlockedResponse()];
        }

        $token = trim((string) ($request->header('X-SMS-DEVICE-TOKEN') ?? ''));
        if ($device->username === null || ! $device->matchesDeviceToken($token)) {
            return [null, $this->loginRequiredResponse()];
        }

        if (! $device->isApproved()) {
            return [null, response()->json([
                'message' => 'تم تسجيل الدخول، والجهاز بانتظار سماح مدير النظام قبل أن يبدأ الإرسال.',
                'code' => 'device_pending_approval',
                'status' => 'pending_approval',
            ], 403)];
        }

        return [$device, null];
    }

    private function findDevice(string $uuid): ?SmsGatewayDevice
    {
        return SmsGatewayDevice::query()
            ->where('device_uuid', mb_substr(trim($uuid), 0, 64))
            ->first();
    }

    /**
     * Refresh SIMs/version/heartbeat on the device row. The real
     * phone model (`name`) is stored only at login ($storeModel),
     * so the panel shows the actual handset that logged in and the
     * name stays empty until then. Never touches account, approval
     * or token fields.
     *
     * @param  array<string, mixed>  $data
     */
    private function refreshDeviceProfile(SmsGatewayDevice $device, array $data, bool $storeModel): SmsGatewayDevice
    {
        if ($storeModel) {
            $name = trim((string) ($data['name'] ?? ''));
            if ($name !== '') {
                $device->name = mb_substr($name, 0, 120);
            }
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

        return $device;
    }

    private function deviceMismatchResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'هذا الحساب مرتبط بهاتف آخر، تواصل مع مدير النظام لفك الارتباط أولاً.',
            'code' => 'device_mismatch',
        ], 403);
    }

    private function loginRequiredResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'يجب تسجيل الدخول بحساب الجهاز داخل تطبيق الرسائل أولاً قبل أن يبدأ هذا الجهاز بالإرسال.',
            'code' => 'device_login_required',
            'status' => 'login_required',
        ], 403);
    }

    /**
     * Limit a message query to what this device may touch:
     * unassigned messages plus its own, never another device's.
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

    private function connectionBlockedResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'أوقف مدير النظام الاتصال بهذا الجهاز تحديداً. لن يتصل هذا الجهاز ولن يرسل حتى يسمح له مدير النظام من إدارة الأجهزة.',
            'code' => 'connection_blocked',
            'status' => 'blocked',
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
