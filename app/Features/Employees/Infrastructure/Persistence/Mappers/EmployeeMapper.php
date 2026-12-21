<?php

namespace App\Features\Employees\Infrastructure\Persistence\Mappers;

use App\Features\Employees\Domain\Entities\EmployeeEntity;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;

final class EmployeeMapper
{
    public static function toEntity(Employee $employee): EmployeeEntity
    {
        return new EmployeeEntity(
            id: $employee->id,
            userId: $employee->user_id,
            branchId: $employee->branch_id,
            jobId: $employee->job_id,
            employeeNumber: $employee->employee_number,
            createdAt: $employee->created_at?->toDateTimeImmutable(),
            updatedAt: $employee->updated_at?->toDateTimeImmutable(),
            job: $employee->relationLoaded('job') && $employee->job !== null
                ? JobMapper::toEntity($employee->job)
                : null,
            user: $employee->relationLoaded('user') && $employee->user !== null ? [
                'id' => $employee->user->id,
                'full_name' => $employee->user->full_name,
                'phone' => $employee->user->phone,
                'gender' => $employee->user->gender?->value,
                'status' => $employee->user->status?->value,
                'role' => $employee->user->role?->value,
                'is_protected' => (bool) $employee->user->is_protected,
                'identity_type' => $employee->user->identity_type?->value,
                'identity_number' => $employee->user->identity_number,
                'identity_expiry_date' => $employee->user->identity_expiry_date?->format('Y-m-d'),
            ] : null,
            branch: $employee->relationLoaded('branch') && $employee->branch !== null ? [
                'id' => $employee->branch->id,
                'name' => $employee->branch->name,
            ] : null,
        );
    }
}
