<?php

namespace App\Features\SmsGateway\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Single-row configuration for the "يد بيد SMS Sender" Android gateway.
 *
 * When `lock_sim_selection` is true, the backend is the master controller:
 * the Flutter app disables its local SIM picker and forces `preferred_sim_slot`.
 */
class SmsGatewaySetting extends Model
{
    protected $table = 'sms_gateway_settings';

    protected $fillable = [
        'enabled',
        'connection_blocked',
        'preferred_sim_slot',
        'lock_sim_selection',
        'poll_interval_seconds',
        'send_delay_ms',
        'device_name',
        'available_sims',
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

    public static function current(): self
    {
        $setting = self::query()->first();
        if ($setting !== null) {
            return $setting;
        }

        $defaultSim = config('services.sms_gateway.default_sim', 1);
        $defaultSim = in_array((int) $defaultSim, [1, 2], true) ? (int) $defaultSim : 1;

        return self::query()->create([
            'enabled' => true,
            'connection_blocked' => false,
            'preferred_sim_slot' => $defaultSim,
            'lock_sim_selection' => (bool) config('services.sms_gateway.lock_sim', false),
            'poll_interval_seconds' => 5,
            'send_delay_ms' => 1500,
        ]);
    }

    /**
     * Payload returned to the Android gateway app on every poll/config call.
     *
     * @return array<string, mixed>
     */
    public function toGatewayPayload(): array
    {
        return [
            // Legacy global switches are retired: control is per
            // device, so these always report the permissive value
            // regardless of any stale stored flag.
            'enabled' => true,
            'connection_blocked' => false,
            'preferred_sim_slot' => $this->preferred_sim_slot,
            'lock_sim_selection' => $this->lock_sim_selection,
            'poll_interval_seconds' => $this->poll_interval_seconds,
            'send_delay_ms' => $this->send_delay_ms,
        ];
    }
}
