<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\DTOs\CreateShipmentDTO;
use App\Features\Customers\Application\Services\PickupLocationService;
use App\Features\Customers\Application\UseCases\BulkTransferShipmentsToWarehouseUseCase;
use App\Features\Customers\Application\UseCases\CreateEmployeeShipmentUseCase;
use App\Features\Customers\Application\UseCases\DeleteCustomerShipmentUseCase;
use App\Features\Customers\Application\UseCases\UpdateCustomerShipmentUseCase;
use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\ShipmentScope;
use App\Features\Customers\Domain\Enums\ShipmentStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\Shipment;
use App\Features\Customers\Presentation\Http\Requests\BulkTransferShipmentsRequest;
use App\Features\Customers\Presentation\Http\Requests\StoreEmployeeShipmentRequest;
use App\Features\Customers\Presentation\Http\Resources\EmployeeShipmentResource;
use App\Features\Customers\Presentation\Http\Resources\ShipmentResource;
use App\Features\Customers\Presentation\Http\Resources\WarehouseTransferResource;
use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Branch employee shipment operations (the employee console): search
 * and inspect the shipments that touch my branch, transfer held
 * shipments into the warehouse, and create shipments at the counter
 * for walk-in customers. Every action follows my branch's
 * shipment_permissions matrix (view/create/edit/delete, each a union
 * of all|branch|warehouse|district|city scopes; default [branch]);
 * anything outside the view scope is invisible (404 on detail) and
 * create/edit/delete outside their scope are refused (403). Admins
 * bypass the matrix.
 */
class EmployeeShipmentController extends Controller
{
    public function __construct(
        private readonly EmployeeRepositoryInterface $employees,
        private readonly BulkTransferShipmentsToWarehouseUseCase $transferToWarehouse,
        private readonly CreateEmployeeShipmentUseCase $createShipment,
        private readonly UpdateCustomerShipmentUseCase $updateShipment,
        private readonly DeleteCustomerShipmentUseCase $deleteShipment,
        private readonly PickupLocationService $pickupLocation,
    ) {}

    public function search(Request $request): JsonResponse
    {
        $employee = $this->employeeFor($request->user());
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $status = $request->string('status')->trim()->toString();
        // `search` is the documented parameter (Ahmed, 2026-12-23);
        // `q` stays accepted for the surfaces already sending it.
        $search = $request->string('search')->trim()->toString();
        if ($search === '') {
            $search = $request->string('q')->trim()->toString();
        }

        $baseQuery = $this->branchShipmentsQuery($employee->branchId, searching: $search !== '');

        $grouped = (clone $baseQuery)
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $counts = ['all' => (int) $grouped->sum()];
        foreach (ShipmentStatus::cases() as $case) {
            $counts[$case->value] = (int) ($grouped[$case->value] ?? 0);
        }

        $query = (clone $baseQuery)
            ->with(['senderBranch', 'receiverBranch', 'schedule'])
            ->withCount('parcels')
            // Newest first, id tiebreak for a stable order across
            // pages when created_at seconds tie.
            ->latest()
            ->latest('id');

        if ($status !== '' && ShipmentStatus::tryFrom($status) !== null) {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $likeOp = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function (Builder $q) use ($search, $likeOp): void {
                $q->where('tracking_number', $likeOp, "%{$search}%")
                    ->orWhere('recipient_phone', $likeOp, "%{$search}%")
                    ->orWhere('recipient_name', $likeOp, "%{$search}%")
                    ->orWhereHas('customer.user', function (Builder $userQuery) use ($search, $likeOp): void {
                        $userQuery->where('phone', $likeOp, "%{$search}%");
                    });
            });
        }

        $paginator = $query->paginate($perPage);

        return response()->json([
            'data' => ShipmentResource::collection($paginator->items()),
            'counts' => $counts,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function show(Request $request, int $shipment): JsonResponse
    {
        $employee = $this->employeeFor($request->user());

        // Detail view follows the search rule: a pending
        // «سأسلم للفرع» shipment may be opened by any active branch.
        $model = $this->branchShipmentsQuery($employee->branchId, searching: true)
            ->where('id', $shipment)
            ->with([
                'parcels', 'schedule', 'trackingEvents',
                'senderBranch', 'receiverBranch',
                'customer.user', 'customer.cityRef', 'customer.districtRef', 'verifications',
            ])
            ->first();

        if ($model === null) {
            abort(404);
        }

        return response()->json(['shipment' => new EmployeeShipmentResource($model)]);
    }

    /**
     * Step 1 of 2: initiate the transfer of one held shipment to the
     * warehouse. The shipment stays at_branch until the warehouse keeper
     * confirms; the keeper is notified once for this transfer.
     */
    public function transferToWarehouse(Request $request, int $shipment): JsonResponse
    {
        $model = Shipment::query()->find($shipment);

        if ($model === null) {
            abort(404);
        }

        $transfers = $this->transferToWarehouse->execute($request->user(), [$model->id]);
        $transfer = $transfers[0];

        return response()->json([
            'message' => 'Warehouse transfer initiated. Awaiting keeper confirmation.',
            'warehouse_transfer' => new WarehouseTransferResource($transfer),
            'shipment' => new ShipmentResource($transfer->shipment),
        ]);
    }

    /**
     * Step 1 of 2, in bulk: initiate transfers for several held shipments
     * at once; the keeper receives ONE notification for the whole batch.
     */
    public function bulkTransferToWarehouse(BulkTransferShipmentsRequest $request): JsonResponse
    {
        $transfers = $this->transferToWarehouse->execute(
            $request->user(),
            $request->validated('shipment_ids'),
        );

        return response()->json([
            'message' => 'Warehouse transfers initiated. Awaiting keeper confirmation.',
            'warehouse_transfers' => WarehouseTransferResource::collection($transfers),
            'count' => count($transfers),
        ]);
    }

    public function store(StoreEmployeeShipmentRequest $request): JsonResponse
    {
        $dto = CreateShipmentDTO::toDto($request->validated());
        $this->authorizeCreate($request->user(), $request->integer('customer_id'), $dto);

        $shipment = $this->createShipment->execute(
            $request->user(),
            $request->integer('customer_id'),
            $dto,
        );

        return response()->json([
            'shipment' => new ShipmentResource($shipment),
            'message' => 'Shipment created successfully.',
        ], 201);
    }

    /**
     * Staff edit: same payload and awaiting_pickup rule as the
     * sender's own edit, gated by the branch's edit scope.
     */
    public function update(StoreEmployeeShipmentRequest $request, int $shipment): JsonResponse
    {
        $model = $this->shipmentForAction($request->user(), $shipment, 'edit');

        $updated = $this->updateShipment->execute(
            $request->user(),
            $model,
            CreateShipmentDTO::toDto($request->validated()),
        );

        return response()->json([
            'shipment' => new ShipmentResource($updated),
            'message' => 'Shipment updated successfully.',
        ]);
    }

    /**
     * Staff delete: hard delete while awaiting_pickup (same rule as
     * the sender's own delete), gated by the branch's delete scope.
     */
    public function destroy(Request $request, int $shipment): JsonResponse
    {
        $model = $this->shipmentForAction($request->user(), $shipment, 'delete');

        $this->deleteShipment->execute($request->user(), $model);

        return response()->json(['message' => 'Shipment deleted successfully.']);
    }

    /**
     * The shipment being created must fall inside the actor branch's
     * create scope. The actor's branch is the prospective origin for
     * the branch scope only (sender_branch_id itself stays unassigned
     * until branch receipt, 2026-12-16), so the default [branch]
     * scope preserves counter creation; district/city are evaluated
     * on the resolved pickup location and the receiver branch, and a
     * counter dropoff counts as physically at the actor's branch for
     * the warehouse scope.
     */
    private function authorizeCreate(User $user, int $customerId, CreateShipmentDTO $dto): void
    {
        if ($user->role === UserRole::Admin) {
            return;
        }

        $employee = $this->employeeFor($user);
        $branch = Branch::query()->find($employee->branchId);

        if ($branch === null) {
            abort(403, __('errors.unauthorized'));
        }

        $customer = Customer::query()->find($customerId);
        $pickup = $this->pickupLocation->resolve($dto, $customer);
        $receiverBranchId = $dto->receiverBranchId
            ?? ($dto->pickupBranchName !== null
                ? Branch::query()->where('name', $dto->pickupBranchName)->value('id')
                : null);

        $prospective = new Shipment;
        $allowed = $prospective->matchesBranchShipmentScope($branch, 'create', [
            'sender_branch_id' => null,
            'actor_branch_id' => $branch->id,
            'receiver_branch_id' => $receiverBranchId !== null ? (int) $receiverBranchId : null,
            'pickup_city_id' => $pickup['pickup_city_id'] ?? $pickup['source_city_id'],
            'pickup_district_id' => $pickup['pickup_district_id'],
            'status' => ShipmentStatus::AwaitingPickup->value,
            'physically_at_branch_id' => $dto->pickupMethod === PickupMethod::BranchDropoff
                ? $branch->id
                : null,
        ]);

        if (! $allowed) {
            abort(403, __('errors.shipment_outside_branch'));
        }
    }

    /**
     * Load a shipment for edit/delete: 404 when it does not exist,
     * 403 when it falls outside the actor branch's scope for the
     * action (empty scope list denies everything). Admins bypass.
     */
    private function shipmentForAction(User $user, int $shipmentId, string $action): Shipment
    {
        $model = Shipment::query()->find($shipmentId);

        if ($model === null) {
            abort(404);
        }

        if ($user->role === UserRole::Admin) {
            return $model;
        }

        $employee = $this->employeeFor($user);
        $branch = Branch::query()->find($employee->branchId);

        if ($branch === null || ! $model->matchesBranchShipmentScope($branch, $action)) {
            abort(403, __('errors.shipment_outside_branch'));
        }

        return $model;
    }

    /**
     * Shipments visible to the given branch: its view scope, plus
     * pending «سأسلم للفرع» shipments under Ahmed's 2026-12-23 rule
     * (automatic listing only for the sender's city/district; search
     * and detail for any active branch). A missing branch row
     * (employee pointing at a deleted branch) sees nothing.
     *
     * @return Builder<Shipment>
     */
    private function branchShipmentsQuery(int $branchId, bool $searching = false): Builder
    {
        $branch = Branch::query()->find($branchId);

        if ($branch === null) {
            return Shipment::query()->whereRaw('1 = 0');
        }

        if (in_array(ShipmentScope::All->value, $branch->shipmentScopesFor('view'), true)) {
            return Shipment::query();
        }

        return Shipment::query()->where(function (Builder $visible) use ($branch, $searching): void {
            $visible->where(fn (Builder $scoped) => $scoped->withinBranchShipmentScope($branch, 'view'))
                ->orWhere(fn (Builder $dropoff) => $dropoff->pendingDropoffVisibleToBranch($branch, $searching));
        });
    }

    private function employeeFor(User $user): EmployeeEntity
    {
        $employee = $this->employees->findByUserId($user->id);

        if ($employee === null) {
            abort(403, __('errors.unauthorized'));
        }

        return $employee;
    }
}
