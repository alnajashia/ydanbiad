<?php

namespace App\Features\Customers\Infrastructure\Persistence\Models;

use App\Features\Audit\Infrastructure\Support\HasAuditColumns;
use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\ShipmentScope;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Domain\Enums\WarehouseState;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'tracking_number',
    'customer_id',
    'status',
    'previous_status',
    'warehouse_state',
    'recipient_name',
    'recipient_phone',
    'recipient_alt_phone',
    'sender_branch_id',
    'receiver_branch_id',
    'pickup_branch_name',
    'pickup_city_id',
    'pickup_district_id',
    'pickup_assigned_branch_id',
    'pickup_method',
    'pickup_person',
    'pickup_address',
    'pickup_area_name',
    'pickup_latitude',
    'pickup_longitude',
    'notes',
    'price_id',
    'trip_id',
    'pickup_courier_id',
    'delivery_courier_id',
    'pickup_assigned_at',
    'delivery_assigned_at',
    'created_by_employee_id',
    'delivery_address',
    'delivery_fee',
    'home_delivery_requested_at',
    'total_weight',
    'total_price',
    'is_favorite',
    'expected_delivery_at',
    'created_by',
    'updated_by',
])]
class Shipment extends Model
{
    use HasAuditColumns, SoftDeletes;

    /**
     * Branch-staff shipment permissions
     * (branches.shipment_permissions, Ahmed 2026-12-17): which
     * shipments a branch's manager / employees / keeper may act on
     * for one action (view|create|edit|delete). Scopes combine as a
     * union; 'all' is exclusive; an empty list matches nothing.
     * Operational surfaces (pickup queue, courier/driver tasks,
     * warehouse transfers, trips, custody) do NOT use this scope —
     * they keep their own assignment-based authorization.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopeWithinBranchShipmentScope(Builder $query, Branch $branch, string $action = 'view'): Builder
    {
        $scopes = $branch->shipmentScopesFor($action);

        if (in_array(ShipmentScope::All->value, $scopes, true)) {
            return $query;
        }

        if ($scopes === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function (Builder $union) use ($branch, $scopes): void {
            foreach ($scopes as $scope) {
                $union->orWhere(function (Builder $q) use ($branch, $scope): void {
                    match ($scope) {
                        ShipmentScope::Branch->value => $q
                            ->where('sender_branch_id', $branch->id)
                            ->orWhere('receiver_branch_id', $branch->id),
                        ShipmentScope::Warehouse->value => $q
                            ->where(function (Builder $held) use ($branch): void {
                                $held->where('status', ShipmentStatus::AtSourceBranch->value)
                                    ->where('sender_branch_id', $branch->id);
                            })
                            ->orWhere(function (Builder $held) use ($branch): void {
                                $held->where('status', ShipmentStatus::AtDestinationBranch->value)
                                    ->where('receiver_branch_id', $branch->id);
                            }),
                        ShipmentScope::District->value => $branch->district_id === null
                            // A branch with no district matches no district.
                            ? $q->whereRaw('1 = 0')
                            : (function () use ($q, $branch): Builder {
                                $districtBranchIds = Branch::query()
                                    ->where('district_id', $branch->district_id)
                                    ->pluck('id')
                                    ->all();

                                $q->where('pickup_district_id', $branch->district_id)
                                    ->orWhere('delivery_address->district_id', $branch->district_id);

                                if ($districtBranchIds !== []) {
                                    $q->orWhereIn('sender_branch_id', $districtBranchIds)
                                        ->orWhereIn('receiver_branch_id', $districtBranchIds);
                                }

                                return $q;
                            })(),
                        ShipmentScope::City->value => (function () use ($q, $branch): Builder {
                            $cityBranchIds = Branch::query()
                                ->where('city_id', $branch->city_id)
                                ->pluck('id')
                                ->all();

                            $q->where('pickup_city_id', $branch->city_id)
                                ->orWhere('delivery_address->city_id', $branch->city_id);

                            if ($cityBranchIds !== []) {
                                $q->orWhereIn('sender_branch_id', $cityBranchIds)
                                    ->orWhereIn('receiver_branch_id', $cityBranchIds);
                            }

                            return $q;
                        })(),
                        default => $q->whereRaw('1 = 0'),
                    };
                });
            }
        });
    }

    /**
     * A «سأسلم للفرع» shipment still with the sender: the customer
     * chose no branch and may hand it to ANY branch in any city, so
     * sender_branch_id stays null until a branch actually receives
     * it (Ahmed, 2026-12-16 / 2026-12-23).
     */
    public function isPendingBranchDropoff(): bool
    {
        return $this->pickup_method === PickupMethod::BranchDropoff
            && $this->status === ShipmentStatus::AwaitingPickup
            && $this->sender_branch_id === null;
    }

    /**
     * Pending branch-dropoff shipments visible to one branch outside
     * its shipment_permissions view scope (Ahmed, 2026-12-23):
     *
     * - Automatic listing (no search term): only branches matching
     *   the sender's city AND district see it. A dropoff shipment
     *   stores no pickup city/district (PickupLocationService leaves
     *   them null), so the sender's location is the customer's
     *   registered city/district, falling back to the saved address;
     *   a pickup city/district recorded on the shipment itself also
     *   counts. When a district is unknown on either side the city
     *   match alone decides, mirroring the pickup-queue fallback.
     * - Search (a term was sent) and detail view: every ACTIVE
     *   branch may find and open it, whatever its city/district, so
     *   the customer really can hand it to any branch.
     *
     * The exception never overrides a branch whose view scope is
     * empty (denied) and never exposes shipments that are not
     * pending dropoffs. Once a branch receives the shipment,
     * sender_branch_id is set and it leaves every other branch's
     * list, leaving only the normal view scope.
     *
     * @param  Builder<Shipment>  $query
     * @return Builder<Shipment>
     */
    public function scopePendingDropoffVisibleToBranch(Builder $query, Branch $branch, bool $searching): Builder
    {
        if ($branch->status !== BranchStatus::Active
            || $branch->shipmentScopesFor('view') === []) {
            return $query->whereRaw('1 = 0');
        }

        $query->where('pickup_method', PickupMethod::BranchDropoff->value)
            ->where('status', ShipmentStatus::AwaitingPickup->value)
            ->whereNull('sender_branch_id');

        if ($searching) {
            return $query;
        }

        return $query->where(function (Builder $geo) use ($branch): void {
            $geo->where(function (Builder $recorded) use ($branch): void {
                $recorded->where('pickup_city_id', $branch->city_id)
                    ->where(function (Builder $district) use ($branch): void {
                        $district->where('pickup_district_id', $branch->district_id)
                            ->orWhereNull('pickup_district_id');
                        if ($branch->district_id === null) {
                            $district->orWhereRaw('1 = 1');
                        }
                    });
            })->orWhereHas('customer', function (Builder $customer) use ($branch): void {
                $customer->where(function (Builder $registered) use ($branch): void {
                    $registered->where('city_id', $branch->city_id)
                        ->where(function (Builder $district) use ($branch): void {
                            $district->where('district_id', $branch->district_id)
                                ->orWhereNull('district_id');
                            if ($branch->district_id === null) {
                                $district->orWhereRaw('1 = 1');
                            }
                        });
                })->orWhereHas('addresses', function (Builder $address) use ($branch): void {
                    $address->where('city_id', $branch->city_id)
                        ->where(function (Builder $district) use ($branch): void {
                            $district->where('district_id', $branch->district_id)
                                ->orWhereNull('district_id');
                            if ($branch->district_id === null) {
                                $district->orWhereRaw('1 = 1');
                            }
                        });
                });
            });
        });
    }

    /**
     * In-memory twin of scopeWithinBranchShipmentScope() for a single
     * (possibly not yet persisted) shipment, used to authorize the
     * create / edit / delete actions. $attributes may override the
     * shipment's fields for a prospective shipment:
     * sender_branch_id, receiver_branch_id, pickup_city_id,
     * pickup_district_id, status, delivery_address,
     * physically_at_branch_id (a counter dropoff being created at the
     * actor's branch counts as physically there) and actor_branch_id
     * (the branch serving a creation counts as its origin for the
     * branch scope only — it must not make district/city scopes
     * match by itself).
     *
     * @param  array<string, mixed>  $attributes
     */
    public function matchesBranchShipmentScope(Branch $branch, string $action, array $attributes = []): bool
    {
        $scopes = $branch->shipmentScopesFor($action);

        if (in_array(ShipmentScope::All->value, $scopes, true)) {
            return true;
        }

        $get = fn (string $key): mixed => array_key_exists($key, $attributes)
            ? $attributes[$key]
            : $this->getAttribute($key);

        $senderBranchId = $get('sender_branch_id') !== null ? (int) $get('sender_branch_id') : null;
        $receiverBranchId = $get('receiver_branch_id') !== null ? (int) $get('receiver_branch_id') : null;
        $status = $get('status');
        $status = $status instanceof ShipmentStatus ? $status->value : $status;
        $deliveryAddress = $get('delivery_address');
        $deliveryAddress = is_array($deliveryAddress) ? $deliveryAddress : [];

        $needsBranchGeo = in_array(ShipmentScope::District->value, $scopes, true)
            || in_array(ShipmentScope::City->value, $scopes, true);
        $senderBranch = ($needsBranchGeo && $senderBranchId !== null) ? Branch::query()->find($senderBranchId) : null;
        $receiverBranch = ($needsBranchGeo && $receiverBranchId !== null) ? Branch::query()->find($receiverBranchId) : null;

        foreach ($scopes as $scope) {
            $matches = match ($scope) {
                ShipmentScope::Branch->value => $senderBranchId === $branch->id
                    || $receiverBranchId === $branch->id
                    || ($attributes['actor_branch_id'] ?? null) === $branch->id,
                ShipmentScope::Warehouse->value => ($attributes['physically_at_branch_id'] ?? null) === $branch->id
                    || ($status === ShipmentStatus::AtSourceBranch->value && $senderBranchId === $branch->id)
                    || ($status === ShipmentStatus::AtDestinationBranch->value && $receiverBranchId === $branch->id),
                ShipmentScope::District->value => $branch->district_id !== null && (
                    (int) ($get('pickup_district_id') ?? 0) === $branch->district_id
                    || $senderBranch?->district_id === $branch->district_id
                    || $receiverBranch?->district_id === $branch->district_id
                    || (int) ($deliveryAddress['district_id'] ?? 0) === $branch->district_id
                ),
                ShipmentScope::City->value => (int) ($get('pickup_city_id') ?? 0) === $branch->city_id
                    || $senderBranch?->city_id === $branch->city_id
                    || $receiverBranch?->city_id === $branch->city_id
                    || (int) ($deliveryAddress['city_id'] ?? 0) === $branch->city_id,
                default => false,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function senderBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'sender_branch_id');
    }

    public function receiverBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'receiver_branch_id');
    }

    public function pickupCity(): BelongsTo
    {
        return $this->belongsTo(City::class, 'pickup_city_id');
    }

    public function pickupDistrict(): BelongsTo
    {
        return $this->belongsTo(District::class, 'pickup_district_id');
    }

    public function pickupAssignedBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'pickup_assigned_branch_id');
    }

    public function shippingPrice(): BelongsTo
    {
        return $this->belongsTo(ShippingPrice::class, 'price_id');
    }

    public function pickupCourier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pickup_courier_id');
    }

    public function deliveryCourier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'delivery_courier_id');
    }

    public function createdByEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'created_by_employee_id');
    }

    public function parcels(): HasMany
    {
        return $this->hasMany(Parcel::class);
    }

    public function schedule(): HasOne
    {
        return $this->hasOne(ShipmentSchedule::class)->latestOfMany();
    }

    public function trackingEvents(): HasMany
    {
        return $this->hasMany(ShipmentTrackingEvent::class)->orderBy('occurred_at');
    }

    public function verifications(): HasMany
    {
        return $this->hasMany(ShipmentVerification::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ShipmentStatus::class,
            'previous_status' => ShipmentStatus::class,
            'warehouse_state' => WarehouseState::class,
            'pickup_method' => PickupMethod::class,
            'pickup_latitude' => 'float',
            'pickup_longitude' => 'float',
            'total_weight' => 'float',
            'total_price' => 'float',
            'is_favorite' => 'boolean',
            'pickup_assigned_at' => 'datetime',
            'delivery_assigned_at' => 'datetime',
            'delivery_address' => 'array',
            'delivery_fee' => 'float',
            'home_delivery_requested_at' => 'datetime',
            'expected_delivery_at' => 'datetime',
        ];
    }
}
