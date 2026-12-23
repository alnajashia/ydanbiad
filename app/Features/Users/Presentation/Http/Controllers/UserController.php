<?php

namespace App\Features\Users\Presentation\Http\Controllers;

use App\Features\Audit\Application\Services\ActivityLogger;
use App\Features\Employees\Application\Support\JobRoleResolver;
use App\Features\Locations\Infrastructure\Persistence\Support\BranchManagerSynchronizer;
use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Users\Application\DTOs\CreateUserDTO;
use App\Features\Users\Application\DTOs\UpdateUserDTO;
use App\Features\Users\Application\Services\CustomerPersonalDataGuard;
use App\Features\Users\Application\Services\UserProtectionGuard;
use App\Features\Users\Application\Services\UserService;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use App\Features\Users\Presentation\Http\Controllers\Concerns\GuardsStaffPersonalData;
use App\Features\Users\Presentation\Http\Requests\StoreUserRequest;
use App\Features\Users\Presentation\Http\Requests\UpdateUserRequest;
use App\Features\Users\Presentation\Http\Resources\UserResource;
use App\Http\Controllers\Controller;
use App\Http\Support\PaginatorAdapter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class UserController extends Controller
{
    use GuardsStaffPersonalData;

    public function __construct(
        private readonly UserService $userService,
        private readonly ActivityLogger $activity,
        private readonly PermissionService $permissions,
    ) {}

    // No blanket admin-target restriction (Ahmed, 2026-12-22): a
    // non-protected system admin is edited, activated, suspended or
    // deleted by whoever holds the matching permission (users.edit /
    // users.activate / users.delete, route middleware, explicit deny
    // wins) exactly like any other user. Only a protected account is
    // untouchable by others (UserProtectionGuard), and only the
    // sensitive sub-actions below keep their own guards: creating or
    // promoting an admin, changing a role, and resetting another
    // user's password or phone. One more exception since
    // 2026-12-23: nobody but the customer himself edits a
    // CUSTOMER's personal data (privacy — CustomerPersonalDataGuard);
    // employees (the system admin included) stay editable by
    // whoever holds the matching permission.

    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        // Optional server-side filters so the admin «العملاء» page
        // lists customers only across every page (role=customer),
        // with search/status applied before pagination — filtering
        // one fetched page on the client hid older customers.
        // Without filters the full account list is unchanged (the
        // employees page account picker reads it).
        $role = UserRole::tryFrom((string) $request->input('role', ''));
        $status = $request->filled('status') ? (string) $request->input('status') : null;
        $search = $request->filled('search') ? trim((string) $request->input('search')) : null;

        return UserResource::collection(PaginatorAdapter::toLengthAwarePaginator(
            $this->userService->paginate($perPage, $role, $status, $search),
            $request,
        ));
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $validated = $request->validated();

        // Only a full admin may create another system admin.
        abort_if(
            ($validated['role'] ?? null) === UserRole::Admin->value
                && ! $this->permissions->isFullAdmin($request->user()),
            403,
            __('errors.admin_account_manage_only'),
        );

        // Born-protected creation always goes through the guard:
        // an unqualified actor gets 403, and a qualified admin gets
        // 422 because a brand-new account cannot yet hold the
        // explicit permissions.manage grant protection requires —
        // create it unprotected, grant إدارة الصلاحيات, then
        // protect it.
        if (! empty($validated['is_protected'])) {
            $newUser = new User;
            UserProtectionGuard::assertActorCanSetProtection($request->user(), $newUser, true);
        }

        $user = $this->userService->create(CreateUserDTO::toDto($validated));

        // A staff account born here (branch manager, courier, …)
        // gets its employee record immediately — the employees
        // list and the assignment pickers read records, so without
        // one the person is invisible there (Ahmed, 2026-12-22).
        $model = User::query()->find($user->id);
        if ($model !== null) {
            JobRoleResolver::ensureEmployeeProfile($model);
        }

        return response()->json(['user' => new UserResource($user)], 201);
    }

    public function show(Request $request, User $user): JsonResponse
    {
        // A protected account's details are the owner's alone
        // (2026-12-22): any other caller — admin or not, whatever
        // permissions he holds — is refused server-side.
        UserProtectionGuard::assertActorCanView($request->user(), $user);

        $entity = $this->userService->find($user->id);

        if ($entity === null) {
            abort(404);
        }

        return response()->json(['user' => new UserResource($entity)]);
    }

    public function update(UpdateUserRequest $request, int $userId): JsonResponse
    {
        $this->guardStaffPersonalEdit($request, $userId);
        $validated = $request->validated();

        $target = User::query()->find($userId);

        if ($target !== null) {
            $isSelf = (int) $request->user()?->id === (int) $target->id;

            // Role changes are permission changes: only a holder of
            // إدارة الصلاحيات may change anyone's role, nobody may
            // change his own, and promoting to admin needs a full
            // admin. Sending the role unchanged stays an ordinary edit.
            if (! empty($validated['role']) && $validated['role'] !== $target->role?->value) {
                abort_if(
                    $isSelf
                        || ! $this->permissions->has($request->user(), 'permissions.manage')
                        || ($validated['role'] === UserRole::Admin->value
                            && ! $this->permissions->isFullAdmin($request->user())),
                    403,
                    __('errors.admin_account_manage_only'),
                );
            }

            // Resetting another user's password, or moving his phone
            // (then using forgot-password on it), is account takeover
            // — reserved to إدارة الصلاحيات holders. Own password
            // goes through POST /me/password.
            $passwordReset = ! empty($validated['password']) && ! $isSelf;
            $phoneMoved = ! empty($validated['phone'])
                && PhoneNumber::normalize((string) $validated['phone']) !== PhoneNumber::normalize((string) $target->phone)
                && ! $isSelf;
            abort_if(
                ($passwordReset || $phoneMoved)
                    && ! $this->permissions->has($request->user(), 'permissions.manage'),
                403,
                __('errors.admin_account_manage_only'),
            );

            // Flipping the protection flag inside the edit form obeys
            // the same rules as the dedicated endpoint: on = system
            // admin with an explicit permissions.manage grant only,
            // and the target must hold that grant explicitly too
            // (422 otherwise); off = the owner himself, still
            // holding that grant.
            if (array_key_exists('is_protected', $validated) && $validated['is_protected'] !== null) {
                UserProtectionGuard::assertActorCanSetProtection(
                    $request->user(),
                    $target,
                    filter_var($validated['is_protected'], FILTER_VALIDATE_BOOLEAN),
                );
            }

            // A protected account can only be modified by its owner.
            UserProtectionGuard::assertActorCanMutate($request->user(), $target);

            // Ahmed (2026-12-23): only the customer himself edits
            // his personal data — admin, employee and permission
            // holders alike are refused. Employees stay editable;
            // a customer's status/role/protection-only change keeps
            // its own separate permission and is not blocked here.
            CustomerPersonalDataGuard::assertOnlyCustomerHimself($request->user(), $target, $validated);

            // Activation is its own permission now: changing the
            // status through the edit form needs users.activate on
            // top of users.edit. Sending the status unchanged (as
            // edit forms do) stays an ordinary edit.
            if (array_key_exists('status', $validated)
                && $validated['status'] !== null
                && $validated['status'] !== $target->status?->value
                && ! $this->permissions->has($request->user(), 'users.activate')) {
                abort(403, __('errors.users_activate_permission_required'));
            }
        }

        $roleBefore = $target?->role;
        $updated = $this->userService->update($userId, UpdateUserDTO::toDto($validated));

        // An explicit role change moves the employee record with
        // it: promoted to branch_manager he holds the «مدير فرع»
        // job (and appears in the employees list and the manager
        // picker); changed away, the branch promotes a successor.
        if ($roleBefore !== null && $updated->role !== $roleBefore) {
            $model = User::query()->find($userId);
            if ($model !== null) {
                $employee = JobRoleResolver::syncEmployeeJobToRole($model);
                if ($employee !== null) {
                    BranchManagerSynchronizer::syncFromEmployee($employee);
                }
            }
        }

        return response()->json(['user' => new UserResource($updated)]);
    }

    public function destroy(Request $request, int $userId): JsonResponse
    {
        abort_if((int) $request->user()?->id === $userId, 403, __('errors.unauthorized'));
        UserProtectionGuard::assertActorCanMutateUserId($request->user(), $userId);

        $this->userService->delete($userId);

        return response()->json(['message' => 'User deleted.']);
    }

    public function activate(Request $request, int $userId): JsonResponse
    {
        UserProtectionGuard::assertActorCanMutateUserId($request->user(), $userId);

        $before = User::query()->find($userId);

        $activated = $this->userService->activate($userId);

        $this->activity->log($request->user(), 'admin.user_activated', $before, [
            'status' => $before?->status?->value,
        ], [
            'status' => 'active',
        ]);

        return response()->json(['user' => new UserResource($activated)]);
    }

    public function suspend(Request $request, int $userId): JsonResponse
    {
        abort_if((int) $request->user()?->id === $userId, 403, __('errors.unauthorized'));
        UserProtectionGuard::assertActorCanMutateUserId($request->user(), $userId);

        $before = User::query()->find($userId);

        $suspended = $this->userService->suspend($userId);

        $this->activity->log($request->user(), 'admin.user_suspended', $before, [
            'status' => $before?->status?->value,
        ], [
            'status' => 'suspended',
        ]);

        return response()->json(['user' => new UserResource($suspended)]);
    }

    /**
     * Turn account protection on or off: PATCH {is_protected: bool}.
     *
     * No permission middleware on purpose — the guards decide, and
     * they are strict here: every caller without an explicit
     * permissions.manage grant as a system admin is rejected, even
     * for a no-op toggle, so this endpoint cannot be used to probe
     * who is protected. Turning it on additionally requires the
     * target himself to hold إدارة الصلاحيات by explicit personal
     * grant (422 otherwise); turning it off additionally requires
     * being the account owner himself.
     */
    public function protection(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'is_protected' => ['required', 'boolean'],
        ]);

        $protected = filter_var($validated['is_protected'], FILTER_VALIDATE_BOOLEAN);

        abort_unless(
            $this->permissions->canUseUserProtection($request->user()),
            403,
            __('errors.user_protect_admin_only'),
        );

        UserProtectionGuard::assertActorCanSetProtection($request->user(), $user, $protected);

        // Changing someone else's account in any other way is blocked
        // by the general guard; the flag flip itself was authorized
        // above (explicit admin turning it on, owner turning it off).
        $before = (bool) $user->is_protected;
        $user->forceFill(['is_protected' => $protected])->save();

        $this->activity->log($request->user(), 'admin.user_protection_changed', $user, [
            'is_protected' => $before,
        ], [
            'is_protected' => $protected,
        ]);

        return response()->json(['user' => new UserResource($this->userService->find($user->id))]);
    }
}
