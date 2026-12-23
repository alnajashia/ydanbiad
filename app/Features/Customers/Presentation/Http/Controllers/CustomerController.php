<?php

namespace App\Features\Customers\Presentation\Http\Controllers;

use App\Features\Customers\Application\DTOs\CreateCustomerDTO;
use App\Features\Customers\Application\DTOs\UpdateCustomerDTO;
use App\Features\Customers\Application\Services\CustomerService;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Presentation\Http\Requests\StoreCustomerRequest;
use App\Features\Customers\Presentation\Http\Requests\UpdateCustomerRequest;
use App\Features\Customers\Presentation\Http\Resources\CustomerResource;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Users\Application\Services\CustomerPersonalDataGuard;
use App\Features\Users\Application\Services\UserProtectionGuard;
use App\Features\Users\Domain\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerService $customerService,
        private readonly PermissionService $permissions,
    ) {}

    /**
     * These routes carry no permission middleware (owner/branch
     * scoping lives here), so an admin acting on OTHER people's
     * customer records must effectively hold the matching users.*
     * permission — a denied admin cannot use /customers as an
     * alternate door around users.view/edit/delete. Owners acting
     * on themselves and branch-scoped employees are unchanged.
     */
    private function guardAdminOnOthers(Request $request, string $code, ?int $targetUserId = null): void
    {
        $user = $request->user();

        abort_if(
            $user->role === UserRole::Admin
                && ($targetUserId === null || (int) $targetUserId !== (int) $user->id)
                && ! $this->permissions->has($user, $code),
            403,
            __('errors.unauthorized'),
        );
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        if ($user->role !== UserRole::Admin && $user->role !== UserRole::Employee) {
            abort(403, __('errors.unauthorized'));
        }

        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        if ($user->role === UserRole::Admin) {
            $this->guardAdminOnOthers($request, 'users.view');

            return CustomerResource::collection(PaginatorAdapter::toLengthAwarePaginator($this->customerService->paginate($perPage), $request));
        }

        // SEC-001: Scope employee access strictly to customers with shipments touching their branch.
        $branchId = Employee::query()->where('user_id', $user->id)->value('branch_id');
        if ($branchId === null) {
            abort(403, __('errors.unauthorized'));
        }

        $scoped = Customer::query()
            ->whereHas('shipments', function ($q) use ($branchId): void {
                $q->where('sender_branch_id', $branchId)
                    ->orWhere('receiver_branch_id', $branchId)
                    ->orWhere('pickup_assigned_branch_id', $branchId);
            })
            ->latest()
            ->paginate($perPage);

        return CustomerResource::collection($scoped);
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        if ($user->role !== UserRole::Admin && (int) $validated['user_id'] !== (int) $user->id) {
            abort(403, __('errors.unauthorized'));
        }

        $this->guardAdminOnOthers($request, 'users.create', (int) $validated['user_id']);
        UserProtectionGuard::assertActorCanMutateUserId($user, (int) $validated['user_id']);

        $customer = $this->customerService->create(CreateCustomerDTO::toDto($validated));

        return response()->json(['customer' => new CustomerResource($customer)], 201);
    }

    public function show(Request $request, int $customer): JsonResponse
    {
        $entity = $this->customerService->find($customer);

        if ($entity === null) {
            abort(404);
        }

        $user = $request->user();
        if ($user->role === UserRole::Employee) {
            $branchId = Employee::query()->where('user_id', $user->id)->value('branch_id');
            $allowed = $branchId !== null && Customer::query()
                ->where('id', $customer)
                ->whereHas('shipments', function ($q) use ($branchId): void {
                    $q->where('sender_branch_id', $branchId)
                        ->orWhere('receiver_branch_id', $branchId)
                        ->orWhere('pickup_assigned_branch_id', $branchId);
                })
                ->exists();
            if (! $allowed) {
                abort(403, __('errors.unauthorized'));
            }
        } elseif ($user->role !== UserRole::Admin && $entity->userId !== $user->id) {
            abort(403, __('errors.unauthorized'));
        }

        $this->guardAdminOnOthers($request, 'users.view', $entity->userId);

        // A protected account's customer details are the owner's
        // alone (2026-12-22), like every other detail of his.
        UserProtectionGuard::assertActorCanViewUserId($user, $entity->userId);

        return response()->json(['customer' => new CustomerResource($entity)]);
    }

    public function update(UpdateCustomerRequest $request, int $customer): JsonResponse
    {
        $entity = $this->customerService->find($customer);

        if ($entity === null) {
            abort(404);
        }

        $user = $request->user();
        if ($user->role !== UserRole::Admin && $entity->userId !== $user->id) {
            abort(403, __('errors.unauthorized'));
        }

        $this->guardAdminOnOthers($request, 'users.edit', $entity->userId);
        UserProtectionGuard::assertActorCanMutateUserId($user, $entity->userId);

        // Ahmed (2026-12-23): the customer's city/district/address
        // is personal data — only the customer himself edits it, so
        // this route is not an alternate door around the users-edit
        // guard. Creating the record for a newly created customer
        // account (store) is creation, untouched.
        CustomerPersonalDataGuard::assertOnlyCustomerHimselfRecord($user, $entity, $request->validated());

        $updated = $this->customerService->update($customer, UpdateCustomerDTO::toDto($request->validated()));

        return response()->json(['customer' => new CustomerResource($updated)]);
    }

    public function destroy(Request $request, int $customer): JsonResponse
    {
        $entity = $this->customerService->find($customer);

        if ($entity === null) {
            abort(404);
        }

        if ($request->user()->role !== UserRole::Admin) {
            abort(403, __('errors.unauthorized'));
        }

        $this->guardAdminOnOthers($request, 'users.delete', $entity->userId);
        UserProtectionGuard::assertActorCanMutateUserId($request->user(), $entity->userId);

        $this->customerService->delete($customer);

        return response()->json(['message' => 'Customer deleted.']);
    }
}
