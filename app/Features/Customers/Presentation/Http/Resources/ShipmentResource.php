<?php

namespace App\Features\Customers\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ShipmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tracking_number' => $this->tracking_number,
            'status' => $this->status?->value ?? $this->status,
            'status_label' => $this->status?->label(),
            'status_description' => $this->status?->description(),
            'warehouse_state' => $this->warehouse_state?->value ?? $this->warehouse_state,
            'task_kind' => $this->when(
                $this->resource->getAttribute('task_kind') !== null,
                fn () => $this->resource->getAttribute('task_kind'),
            ),
            'pickup_courier_id' => $this->pickup_courier_id,
            'delivery_courier_id' => $this->delivery_courier_id,
            'pickup_assigned_at' => $this->pickup_assigned_at?->toAtomString(),
            'delivery_assigned_at' => $this->delivery_assigned_at?->toAtomString(),
            'created_by_employee_id' => $this->created_by_employee_id,
            'delivery_address' => $this->delivery_address,
            'delivery_fee' => $this->delivery_fee !== null ? (float) $this->delivery_fee : null,
            'home_delivery_requested_at' => $this->home_delivery_requested_at?->toAtomString(),
            'recipient_name' => $this->recipient_name,
            'recipient_phone' => $this->recipient_phone,
            'recipient_alt_phone' => $this->recipient_alt_phone,
            'sender_branch' => $this->whenLoaded('senderBranch', fn () => [
                'id' => $this->senderBranch->id,
                'name' => $this->senderBranch->name,
            ]),
            'receiver_branch' => $this->whenLoaded('receiverBranch', fn () => [
                'id' => $this->receiverBranch->id,
                'name' => $this->receiverBranch->name,
            ]),
            'pickup_branch_name' => $this->pickup_branch_name,
            'pickup_city_id' => $this->pickup_city_id,
            'pickup_district_id' => $this->pickup_district_id,
            'pickup_assigned_branch_id' => $this->pickup_assigned_branch_id,
            'pickup_city' => $this->whenLoaded('pickupCity', fn () => $this->pickupCity ? [
                'id' => $this->pickupCity->id,
                'name_ar' => $this->pickupCity->name_ar,
            ] : null),
            'pickup_district' => $this->whenLoaded('pickupDistrict', fn () => $this->pickupDistrict ? [
                'id' => $this->pickupDistrict->id,
                'name_ar' => $this->pickupDistrict->name_ar,
            ] : null),
            'pickup_courier' => $this->whenLoaded('pickupCourier', fn () => $this->pickupCourier ? [
                'id' => $this->pickupCourier->id,
                'name' => $this->pickupCourier->full_name,
                'phone' => $this->pickupCourier->phone,
            ] : null),
            'sender_name' => $this->whenLoaded('customer', fn () => $this->customer?->user?->full_name),
            'sender_phone' => $this->whenLoaded('customer', fn () => $this->customer?->user?->phone),
            'pickup_method' => $this->pickup_method?->value ?? $this->pickup_method,
            'pickup_person' => $this->pickup_person,
            'pickup_address' => $this->pickup_address,
            'pickup_area_name' => $this->pickup_area_name,
            'pickup_latitude' => $this->pickup_latitude,
            'pickup_longitude' => $this->pickup_longitude,
            'notes' => $this->notes,
            // Null until the actual weight is recorded at pickup /
            // branch receipt — never an invented 0 or estimate.
            'total_weight' => $this->total_weight !== null ? (float) $this->total_weight : null,
            'total_price' => $this->total_price !== null ? (float) $this->total_price : null,
            'parcels_count' => $this->whenLoaded('parcels', fn () => $this->parcels->count(), $this->parcels_count ?? 0),
            'is_favorite' => (bool) $this->is_favorite,
            'expected_delivery_at' => $this->expected_delivery_at?->toAtomString(),
            'schedule' => $this->whenLoaded('schedule', fn () => $this->schedule ? [
                'schedule_type' => $this->schedule->schedule_type,
                'scheduled_date' => $this->schedule->scheduled_date?->format('Y-m-d'),
                'time_slot' => $this->schedule->time_slot?->value ?? $this->schedule->time_slot,
                'notes' => $this->schedule->notes,
            ] : null),
            'parcels' => ParcelResource::collection($this->whenLoaded('parcels')),
            'tracking_events' => ShipmentTrackingEventResource::collection($this->whenLoaded('trackingEvents')),
            'created_at' => $this->created_at?->toAtomString(),
            'updated_at' => $this->updated_at?->toAtomString(),
        ];
    }
}
