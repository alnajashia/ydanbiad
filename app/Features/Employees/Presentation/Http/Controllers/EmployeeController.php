<?php

namespace App\Features\Employees\Presentation\Http\Controllers;

use App\Features\Employees\Application\DTOs\CreateEmployeeDTO;
use App\Features\Employees\Application\DTOs\UpdateEmployeeDTO;
use App\Features\Employees\Application\Services\EmployeeService;
use App\Features\Employees\Application\UseCases\CreateBranchEmployeeUseCase;
use App\Features\Employees\Presentation\Http\Requests\StoreAdminEmployeeWithAccountRequest;
use App\Features\Employees\Presentation\Http\Requests\StoreEmployeeRequest;
use App\Features\Employees\Presentation\Http\Requests\UpdateEmployeeRequest;
use App\Features\Employees\Presentation\Http\Resources\EmployeeResource;
use App\Features\Users\Application\Services\UserProtectionGuard;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Presentation\Http\Controllers\Concerns\GuardsStaffPersonalData;
use App\Features\Users\Presentation\Http\Resources\UserResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class EmployeeController extends Controller
{
    use GuardsStaffPersonalData;

    public function __construct(
        private readonly EmployeeService $employeeService,
        private readonly CreateBranchEmployeeUseCase $createWithAccount,
    ) {}

    // No blanket admin-target restriction (Ahmed, 2026-12-22): the
    // employee profile of a non-protected admin is attached, edited
    // or deleted by whoever holds employees.create/edit/delete
    // (route middleware, explicit deny wins, branch scoping in the
    // service). Only a protected account's profile is untouchable
    // by others (UserProtectionGuard).

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);
        $branchId = $request->integer('branch_id') ?: null;
        $jobId = $request->integer('job_id') ?: null;
        $search = $request->filled('search') ? trim((string) $request->input('search')) : null;

        return EmployeeResource::collection(PaginatorAdapter::toLengthAwarePaginator($this->employeeService->paginate($request->user(), $perPage, $branchId, $search, $jobId), $request));
    }

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        // Attaching an employee profile to an existing account
        // changes that account's role — never on a protected account
        // by someone other than its owner.
        UserProtectionGuard::assertActorCanMutateUserId($request->user(), (int) $request->validated()['user_id']);

        // Staff may not attach a profile to themselves to change
        // their own job/role; only an admin manages his own profile.
        abort_if(
            (int) $request->validated()['user_id'] === (int) $request->user()?->id
                && $request->user()?->role !== UserRole::Admin,
            403,
            __('errors.unauthorized'),
        );

        $employee = $this->employeeService->create($request->user(), CreateEmployeeDTO::toDto($request->validated()));

        return response()->json(['employee' => new EmployeeResource($employee)], 201);
    }

    /**
     * Admin one-step creation: new account data + employee profile in
     * a single form (Ahmed, 2026-12-17), any branch and any job.
     */
    public function storeWithAccount(StoreAdminEmployeeWithAccountRequest $request): JsonResponse
    {
        if ($request->user()->role !== UserRole::Admin) {
            abort(403, __('errors.unauthorized'));
        }

        $result = $this->createWithAccount->execute($request->user(), $request->validated(), allowManagerJob: true);

        return response()->json([
            'employee' => new EmployeeResource($result['employee']),
            'user' => new UserResource($result['user']),
        ], 201);
    }

    public function show(Request $request, int $employee): JsonResponse
    {
        $entity = $this->employeeService->find($request->user(), $employee);

        if ($entity === null) {
            abort(404);
        }

        // A protected account's employee details are the owner's
        // alone (2026-12-22), like the user detail.
        UserProtectionGuard::assertActorCanViewUserId($request->user(), $entity->userId);

        return response()->json(['employee' => new EmployeeResource($entity)]);
    }

    public function update(UpdateEmployeeRequest $request, int $employee): JsonResponse
    {
        $entity = $this->employeeService->find($request->user(), $employee);

        if ($entity === null) {
            abort(404);
        }

        $this->guardStaffPersonalEdit($request, $entity->userId);
        UserProtectionGuard::assertActorCanMutateUserId($request->user(), $entity->userId);

        $updated = $this->employeeService->update($request->user(), $employee, UpdateEmployeeDTO::toDto($request->validated()));

        return response()->json(['employee' => new EmployeeResource($updated)]);
    }

    public function destroy(Request $request, int $employee): JsonResponse
    {
        $entity = $this->employeeService->find($request->user(), $employee);

        if ($entity === null) {
            abort(404);
        }

        UserProtectionGuard::assertActorCanMutateUserId($request->user(), $entity->userId);

        $this->employeeService->delete($employee);

        return response()->json(['message' => 'Employee deleted.']);
    }
}
