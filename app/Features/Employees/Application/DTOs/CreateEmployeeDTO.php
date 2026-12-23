<?php

namespace App\Features\Employees\Application\DTOs;

final readonly class CreateEmployeeDTO
{
    public function __construct(
        public int $userId,
        // Null for a system admin («مدير نظام» needs no branch).
        public ?int $branchId,
        public int $jobId,
        public ?string $employeeNumber = null,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function toDto(array $data): self
    {
        return new self(
            userId: (int) $data['user_id'],
            branchId: isset($data['branch_id']) ? (int) $data['branch_id'] : null,
            jobId: (int) $data['job_id'],
            employeeNumber: $data['employee_number'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toPersistenceArray(): array
    {
        return array_filter([
            'user_id' => $this->userId,
            'branch_id' => $this->branchId,
            'job_id' => $this->jobId,
            'employee_number' => $this->employeeNumber,
        ], static fn (mixed $v): bool => $v !== null);
    }
}
