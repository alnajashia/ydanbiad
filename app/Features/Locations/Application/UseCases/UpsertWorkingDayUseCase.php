<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\WorkingDay;
use App\Features\Locations\Application\Support\BranchScheduleAuthorizer;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * Working-day settings are upserted by (branch, weekday): the settings
 * screen always posts the whole week, so a second save of the same
 * weekday updates the row instead of failing on the unique key.
 */
class UpsertWorkingDayUseCase
{
    public function __construct(
        private readonly BranchScheduleAuthorizer $authorizer,
    ) {}

    public function execute(
        User $actor,
        ?int $branchId,
        int $weekday,
        bool $isOpen,
        ?string $openTime,
        ?string $closeTime,
    ): WorkingDay {
        $resolvedBranchId = $this->authorizer->resolveBranchId($actor, $branchId);

        if ($resolvedBranchId === null) {
            abort(422, __('errors.working_days_belong_to_branch'));
        }

        return WorkingDay::query()->updateOrCreate(
            ['branch_id' => $resolvedBranchId, 'weekday' => $weekday],
            ['is_open' => $isOpen, 'open_time' => $openTime, 'close_time' => $closeTime],
        );
    }
}
