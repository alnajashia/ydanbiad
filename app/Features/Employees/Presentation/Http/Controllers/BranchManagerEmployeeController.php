<?php

namespace App\Features\Employees\Presentation\Http\Controllers;

use App\Features\Employees\Application\DTOs\CreateEmployeeDTO;
use App\Features\Employees\Application\Support\BranchEmployeeAuthorizer;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Employees\Application\UseCases\CreateBranchEmployeeUseCase;
use App\Features\Employees\Application\UseCases\CreateEmployeeUseCase;
use App\Features\Employees\Infrastructure\Persistence\Models\Job;
use App\Features\Employees\Presentation\Http\Requests\StoreBranchEmployeeRequest;
use App\Features\Employees\Presentation\Http\Requests\StoreExistingBranchEmployeeRequest;
use App\Features\Employees\Presentation\Http\Resources\EmployeeResource;
use App\Features\Locations\Infrastructure\Persistence\Support\BranchManagerSynchronizer;
use App\Features\Users\Application\Services\UserProtectionGuard;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Features\Users\Presentation\Http\Resources\UserResource;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Branch-manager console: create an employee of the manager's own
 * branch in one step (account + profile), and the job catalog for
 * the creation form's dropdown. The «مدير فرع» job is excluded from
 * the catalog here because a manager cannot appoint another manager.
 */
class BranchManagerEmployeeController extends Controller
{
    public function __construct(
        private readonly CreateBranchEmployeeUseCase $createBranchEmployee,
        private readonly CreateEmployeeUseCase $createEmployee,
        private readonly BranchEmployeeAuthorizer $authorizer,
    ) {}

    public function store(StoreBranchEmployeeRequest $request): JsonResponse
    {
        $result = $this->createBranchEmployee->execute($request->user(), $request->validated());

        return response()->json([
            'employee' => new EmployeeResource($result['employee']),
            'user' => new UserResource($result['user']),
        ], 201);
    }

    /**
     * Existing staff accounts with no employee profile yet, for the
     * «اختيار حساب مستخدم موجود» mode of the creation form. Customers,
     * admins and branch managers are never offered here.
     */
    public function availableUsers(Request $request): JsonResponse
    {
        $this->authorizer->ownBranchId($request->user());

        $users = User::query()
            ->whereIn('role', [UserRole::Employee, UserRole::WarehouseKeeper, UserRole::Courier, UserRole::Driver])
            ->whereDoesntHave('employee')
            ->orderBy('full_name')
            ->get()
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'full_name' => $user->full_name,
                'phone' => $user->phone,
                'role' => $user->role->value,
            ]);

        return response()->json(['users' => $users]);
    }

    /**
     * Assign an existing account as an employee of the manager's own
     * branch. The «مدير فرع» job stays admin-only, and the account
     * role follows the job (JobRoleResolver, applied centrally in
     * CreateEmployeeUseCase: «موصل» → courier, «سائق» → driver…).
     */
    public function storeExisting(StoreExistingBranchEmployeeRequest $request): JsonResponse
    {
        $branchId = $this->authorizer->ownBranchId($request->user())
            ?? throw ValidationException::withMessages(['branch_id' => 'حدد الفرع الذي سيعمل فيه الموظف.']);

        $data = $request->validated();
        $job = Job::query()->findOrFail((int) $data['job_id']);

        if ($job->name === BranchManagerSynchronizer::MANAGER_JOB_NAME) {
            throw ValidationException::withMessages([
                'job_id' => 'لا يمكن لمدير الفرع تعيين مدير فرع آخر؛ تعيين مديري الفروع من صلاحيات مدير النظام.',
            ]);
        }

        // «مدير نظام» is never a branch manager's to assign (2026-12-23).
        if (JobRoleResolver::isAdminJobName($job->name)) {
            abort(403, __('errors.admin_account_manage_only'));
        }

        $user = User::query()->findOrFail((int) $data['user_id']);

        UserProtectionGuard::assertActorCanMutate($request->user(), $user);

        if (! in_array($user->role, [UserRole::Employee, UserRole::WarehouseKeeper, UserRole::Courier, UserRole::Driver], true)) {
            throw ValidationException::withMessages([
                'user_id' => 'لا يمكن إسناد هذا الحساب كموظف فرع.',
            ]);
        }

        $employee = $this->createEmployee->execute(new CreateEmployeeDTO(
            userId: (int) $user->id,
            branchId: $branchId,
            jobId: (int) $job->id,
            employeeNumber: $data['employee_number'] ?? null,
        ));

        return response()->json([
            'employee' => new EmployeeResource($employee),
            'user' => ['id' => $user->id, 'full_name' => $user->full_name, 'phone' => $user->phone, 'role' => $user->refresh()->role->value],
        ], 201);
    }

    public function jobs(): JsonResponse
    {
        $jobs = Job::query()
            ->where('name', '!=', BranchManagerSynchronizer::MANAGER_JOB_NAME)
            ->where('name', '!=', JobRoleResolver::ADMIN_JOB_NAME)
            ->orderBy('name')
            ->get()
            ->map(fn (Job $job): array => [
                'id' => $job->id,
                'name' => $job->name,
                'created_at' => $job->created_at?->format(DATE_ATOM),
                'updated_at' => $job->updated_at?->format(DATE_ATOM),
            ]);

        return response()->json(['jobs' => $jobs]);
    }
}
