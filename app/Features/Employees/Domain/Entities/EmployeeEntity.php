<?php

namespace App\Features\Employees\Domain\Entities;

use DateTimeImmutable;

final readonly class EmployeeEntity
{
    public function __construct(
        public ?int $id,
        public int $userId,
        // Null until assigned to a branch: a staff account created
        // by role owns a record before any branch does.
        public ?int $branchId,
        public int $jobId,
        public ?string $employeeNumber = null,
        public ?DateTimeImmutable $createdAt = null,
        public ?DateTimeImmutable $updatedAt = null,
        public ?JobEntity $job = null,
        /** @var array{id: int, full_name: string, phone: string, gender: ?string, status: ?string, role: ?string, is_protected: bool, identity_type: ?string, identity_number: ?string, identity_expiry_date: ?string}|null */
        public ?array $user = null,
        /** @var array{id: int, name: string}|null */
        public ?array $branch = null,
    ) {}
}
