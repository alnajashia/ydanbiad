<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\Holiday;
use App\Features\Locations\Application\Support\BranchScheduleAuthorizer;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

class CreateHolidayUseCase
{
    public function __construct(
        private readonly BranchScheduleAuthorizer $authorizer,
    ) {}

    public function execute(User $actor, ?int $branchId, string $date, string $name): Holiday
    {
        $resolvedBranchId = $this->authorizer->resolveBranchId($actor, $branchId);

        $duplicate = Holiday::query()
            ->where('date', $date)
            ->where(function ($query) use ($resolvedBranchId): void {
                if ($resolvedBranchId === null) {
                    $query->whereNull('branch_id');
                } else {
                    $query->where('branch_id', $resolvedBranchId);
                }
            })
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'date' => [__('errors.holiday_already_exists')],
            ]);
        }

        return Holiday::query()->create([
            'branch_id' => $resolvedBranchId,
            'date' => $date,
            'name' => $name,
        ]);
    }
}
