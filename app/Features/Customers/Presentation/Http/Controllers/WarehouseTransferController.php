<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\UseCases\ConfirmWarehouseTransferUseCase;
use App\Features\Customers\Domain\Enums\WarehouseTransferStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\WarehouseTransfer;
use App\Features\Customers\Presentation\Http\Resources\WarehouseTransferResource;
use App\Features\Employees\Domain\Repositories\EmployeeRepositoryInterface;
use App\Features\Users\Domain\Enums\UserRole;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class WarehouseTransferController extends Controller
{
    public function __construct(
        private readonly ConfirmWarehouseTransferUseCase $confirmTransfer,
        private readonly EmployeeRepositoryInterface $employees,
    ) {}

    /**
     * Pending transfers for the keeper's own branch, newest first.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $keeper = $this->employees->findByUserId($request->user()->id);

        $query = WarehouseTransfer::query()
            ->with(['shipment', 'initiatedBy.user', 'confirmedBy.user'])
            ->where('status', WarehouseTransferStatus::Pending)
            ->latest();

        if ($request->user()->role !== UserRole::Admin) {
            if ($keeper === null || $keeper->branchId === null) {
                $query->whereRaw('1 = 0');
            } else {
                // The holding branch is sender_branch_id, falling back to
                // receiver_branch_id — the same convention the confirm use
                // case enforces.
                $query->whereHas('shipment', function ($shipmentQuery) use ($keeper): void {
                    $shipmentQuery->whereRaw('COALESCE(sender_branch_id, receiver_branch_id) = ?', [$keeper->branchId]);
                });
            }
        }

        return WarehouseTransferResource::collection($query->paginate($perPage));
    }

    public function confirm(Request $request, int $transfer): JsonResponse
    {
        $confirmed = $this->confirmTransfer->execute($request->user(), $transfer);

        return response()->json([
            'message' => 'Warehouse transfer confirmed.',
            'warehouse_transfer' => new WarehouseTransferResource($confirmed),
        ]);
    }
}
