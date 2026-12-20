<?php

namespace App\Features\SmsGateway\Presentation\Http\Controllers;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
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

    public function messages(Request $request): JsonResponse
    {
        $this->ensureAdmin($request);

        $status = $request->query('status');
        $perPage = min(max((int) $request->query('per_page', 25), 5), 100);

        $query = SmsMessage::query()->latest('id');
        if (is_string($status) && in_array($status, ['queued', 'sending', 'sent', 'failed'], true)) {
            $query->where('status', $status);
        }

        $page = $query->paginate($perPage);

        return response()->json([
            'data' => $page->items(),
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
}
