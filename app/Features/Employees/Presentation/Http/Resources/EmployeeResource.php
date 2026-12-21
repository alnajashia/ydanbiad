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

        // Same rule as UserResource: is_protected is visible only
        // to a system admin with an explicit permissions.manage
        // grant; everyone else does not receive the field at all.
        if (is_array($user) && ! app(PermissionService::class)->canUseUserProtection($request->user())) {
            unset($user['is_protected']);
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
