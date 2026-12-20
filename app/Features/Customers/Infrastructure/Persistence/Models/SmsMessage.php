<?php

namespace App\Features\Customers\Infrastructure\Persistence\Models;

use App\Features\SmsGateway\Infrastructure\Persistence\Models\SmsGatewayDevice;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Database\Factories\SmsMessageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SMS outbox consumed by the self-hosted Android SMS Gateway app
 * ("يد بيد SMS Sender") via /api/sms-gateway/pending & /report.
 */
#[Fillable([
    'recipient_phone',
    'body',
    'purpose',
    'shipment_id',
    'user_id',
    'gateway_device_id',
    'gateway_device_name',
    'status',
    'attempts',
    'sim_slot_used',
    'sent_at',
    'failed_at',
    'error_message',
])]
class SmsMessage extends Model
{
    /** @use HasFactory<SmsMessageFactory> */
    use HasFactory;

    protected static function newFactory(): SmsMessageFactory
    {
        return SmsMessageFactory::new();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'gateway_device_id' => 'integer',
            'sim_slot_used' => 'integer',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The sender phone this message is assigned to / was claimed by.
     * Devices are deleted permanently, so after deletion this is
     * null and the admin log falls back to the `gateway_device_name`
     * snapshot taken when the device was deleted.
     */
    public function gatewayDevice(): BelongsTo
    {
        return $this->belongsTo(SmsGatewayDevice::class, 'gateway_device_id');
    }
}
