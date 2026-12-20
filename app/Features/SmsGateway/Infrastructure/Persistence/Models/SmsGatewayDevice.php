<?php

namespace App\Features\SmsGateway\Infrastructure\Persistence\Models;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One sender phone running the "يد بيد SMS Sender" Android gateway
 * app, represented by the account the admin created for it
 * (username + hashed password, like an employee account).
 *
 * The account starts unbound: `device_uuid` and `name` (the real
 * phone model) are empty until the first in-app login binds the
 * phone and extracts its model. Afterwards the admin controls this
 * phone alone: allow/block its connection, enable/disable sending,
 * force its SIM slot, reset its password or phone binding, or
 * delete it. Deletion is permanent: the row is removed entirely,
 * so its username (and bound phone UUID) are freed and the admin
 * can immediately create a fresh account with the same username.
 * Past messages keep only a snapshot of the device name.
 *
 * Sending requires approval: automatically at login when
 * `auto_allow` is on, otherwise after the admin approves the
 * device (`approved_at`/`approved_by`). Login also issues a random
 * device token (only its SHA-256 hash is stored) that the app must
 * send as X-SMS-DEVICE-TOKEN on every poll/report, and stamps
 * `last_login_at`. Until allowed, effective settings report
 * enabled = false.
 */
class SmsGatewayDevice extends Model
{

    protected $table = 'sms_gateway_devices';

    protected $fillable = [
        'device_uuid',
        'name',
        'enabled',
        'connection_blocked',
        'preferred_sim_slot',
        'lock_sim_selection',
        'poll_interval_seconds',
        'send_delay_ms',
        'available_sims',
        'app_version',
        'platform',
        'last_heartbeat_at',
        'username',
        'password_hash',
        'auto_allow',
        'approved_at',
        'approved_by',
        'device_token_hash',
        'last_login_at',
    ];

    /**
     * Password and device-token hashes must never leave the server.
     *
     * @var list<string>
     */
    protected $hidden = ['password_hash', 'device_token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'connection_blocked' => 'boolean',
            'preferred_sim_slot' => 'integer',
            'lock_sim_selection' => 'boolean',
            'poll_interval_seconds' => 'integer',
            'send_delay_ms' => 'integer',
            'available_sims' => 'array',
            'last_heartbeat_at' => 'datetime',
            'auto_allow' => 'boolean',
            'approved_at' => 'datetime',
            'last_login_at' => 'datetime',
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SmsMessage::class, 'gateway_device_id');
    }

    /**
     * Admin who approved this device.
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    /**
     * Lifecycle shown to the admin and the app: blocked (connection
     * cut by the admin) wins over not_logged_in (account created,
     * phone has not logged in / not bound yet), which wins over
     * approved (allowed to send) and pending_approval (logged in,
     * still waiting for the admin to allow it).
     */
    public function approvalStatus(): string
    {
        if ($this->connection_blocked) {
            return 'blocked';
        }

        if ($this->device_uuid === null || $this->last_login_at === null) {
            return 'not_logged_in';
        }

        return $this->isApproved() ? 'approved' : 'pending_approval';
    }

    /**
     * Issue a fresh random device token: store only its SHA-256
     * hash and return the plaintext once, for the login response.
     * Any previously issued token stops working immediately.
     */
    public function issueDeviceToken(): string
    {
        $token = Str::random(64);
        $this->device_token_hash = hash('sha256', $token);
        $this->save();

        return $token;
    }

    public function matchesDeviceToken(?string $token): bool
    {
        if ($token === null || $token === '' || $this->device_token_hash === null) {
            return false;
        }

        return hash_equals($this->device_token_hash, hash('sha256', $token));
    }

    /**
     * Connected = heartbeat seen recently (generously: at least a
     * minute, or three poll intervals) and the admin has not blocked
     * this device's connection.
     */
    public function isConnected(): bool
    {
        return ! $this->connection_blocked
            && $this->last_heartbeat_at !== null
            && $this->last_heartbeat_at->gt(
                now()->subSeconds(max(60, $this->poll_interval_seconds * 3))
            );
    }

    /**
     * Settings this device must actually obey. Per-device control is
     * authoritative: ONLY this device's own switches decide. The
     * legacy global enabled/connection_blocked flags are retired
     * (their admin UI was deleted) and are ignored here, so a stale
     * global value can never stop an allowed device. The $global
     * argument is kept only for call-site compatibility.
     *
     * @return array<string, mixed>
     */
    public function effectiveSettings(?SmsGatewaySetting $global = null): array
    {
        return [
            // Sending requires this device's switch on, no per-device
            // block, and an approved login — a pending device never sends.
            'enabled' => $this->enabled
                && $this->isApproved()
                && ! $this->connection_blocked,
            'connection_blocked' => $this->connection_blocked,
            'preferred_sim_slot' => $this->preferred_sim_slot,
            'lock_sim_selection' => $this->lock_sim_selection,
            'poll_interval_seconds' => $this->poll_interval_seconds,
            'send_delay_ms' => $this->send_delay_ms,
        ];
    }

    /**
     * Device shape shared by the register response and the admin list
     * (the admin list adds sent/failed counts on top).
     *
     * @return array<string, mixed>
     */
    public function toDevicePayload(): array
    {
        return [
            'id' => $this->id,
            'device_uuid' => $this->device_uuid,
            'name' => $this->name,
            'enabled' => $this->enabled,
            'connection_blocked' => $this->connection_blocked,
            'preferred_sim_slot' => $this->preferred_sim_slot,
            'lock_sim_selection' => $this->lock_sim_selection,
            'poll_interval_seconds' => $this->poll_interval_seconds,
            'send_delay_ms' => $this->send_delay_ms,
            'available_sims' => $this->available_sims ?? [],
            'app_version' => $this->app_version,
            'platform' => $this->platform,
            'last_heartbeat_at' => $this->last_heartbeat_at?->toIso8601String(),
            'is_connected' => $this->isConnected(),
            'username' => $this->username,
            // The password itself is hashed and never displayed;
            // the panel only needs to know one is set.
            'has_password' => $this->password_hash !== null,
            'auto_allow' => $this->auto_allow,
            'bound' => $this->device_uuid !== null,
            'status' => $this->approvalStatus(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approved_by' => $this->approved_by,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
