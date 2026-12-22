<?php

namespace App\Features\Employees\Presentation\Http\Resources;

use App\Features\Permissions\Application\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class EmployeeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->user;

        // Same read-only visibility as UserResource (2026-12-22):
        // staff who can view employees (employees.view route
        // middleware) receive user.is_protected in the employees
        // list so the UI hides every action — details included —
        // on a protected account (the detail endpoint itself
        // refuses non-owners server-side); a system admin
        // with an explicit permissions.manage grant sees it
        // everywhere. Toggling protection stays explicit-grant
        // only — visibility grants no power over the account.
        if (is_array($user)
            && ! app(PermissionService::class)->canUseUserProtection($request->user())
            && ! in_array($request->route()?->getName(), ['employees.index', 'employees.show'], true)) {
            unset($user['is_protected']);
        } elseif (is_array($user) && array_key_exists('is_protected', $user)) {
            $user['is_protected'] = (bool) $user['is_protected'];
        }

        return [
            'id' => $this->id,
            'user_id' => $this->userId,
            'branch_id' => $this->branchId,
            'job_id' => $this->jobId,
            'job' => $this->job !== null ? new JobResource($this->job) : null,
            'user' => $user,
            'branch' => $this->branch,
            'employee_number' => $this->employeeNumber,
            'created_at' => $this->createdAt?->format(DATE_ATOM),
            'updated_at' => $this->updatedAt?->format(DATE_ATOM),
        ];
    }
}
