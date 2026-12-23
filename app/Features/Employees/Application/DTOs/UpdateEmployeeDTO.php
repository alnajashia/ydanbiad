<?php

namespace App\Features\Employees\Application\DTOs;

final readonly class UpdateEmployeeDTO
{
    public function __construct(
        public ?int $branchId = null,
        public ?int $jobId = null,
        public ?string $employeeNumber = null,
        // Distinguishes «branch_id sent as null» (clear it — a system
        // admin needs no branch) from «not sent» (leave it).
        public bool $branchProvided = false,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function toDto(array $data): self
    {
        return new self(
            branchId: isset($data['branch_id']) ? (int) $data['branch_id'] : null,
            branchProvided: array_key_exists('branch_id', $data),
            jobId: isset($data['job_id']) ? (int) $data['job_id'] : null,
            employeeNumber: $data['employee_number'] ?? null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toPersistenceArray(): array
    {
        $data = array_filter([
            'job_id' => $this->jobId,
            'employee_number' => $this->employeeNumber,
        ], static fn (mixed $v): bool => $v !== null);

        if ($this->branchProvided) {
            $data['branch_id'] = $this->branchId;
        }

        return $data;
    }
}
