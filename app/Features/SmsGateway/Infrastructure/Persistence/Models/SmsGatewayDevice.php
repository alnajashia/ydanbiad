<?php

namespace App\Features\SmsGateway\Infrastructure\Persistence\Models;

use App\Features\Customers\Infrastructure\Persistence\Models\SmsMessage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * One phone running the "يد بيد SMS Sender" Android gateway app.
 *
 * The app generates a stable `device_uuid` once and sends it as the
 * X-SMS-DEVICE-ID header (and in the register payload); the first
 * contact auto-creates this row with defaults copied from the global
 * SmsGatewaySetting. Afterwards the admin controls this phone alone:
 * enable/disable sending, block its connection entirely, force its
 * SIM slot, or delete it. Deletion is a soft-delete tombstone — the
 * row remains so the same device_uuid can never re-register.
 */
class SmsGatewayDevice extends Model
{
    use SoftDeletes;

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
    ];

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
        ];
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SmsMessage::class, 'gateway_device_id');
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
     * Settings this device must actually obey: the global master
     * switches AND this device's own switches, with this device's
     * SIM/poll/delay values.
     *
     * @return array<string, mixed>
     */
    public function effectiveSettings(SmsGatewaySetting $global): array
    {
        return [
            'enabled' => $global->enabled
                && $this->enabled
                && ! $global->connection_blocked
                && ! $this->connection_blocked,
            'connection_blocked' => $global->connection_blocked || $this->connection_blocked,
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
        ];
    }
}
