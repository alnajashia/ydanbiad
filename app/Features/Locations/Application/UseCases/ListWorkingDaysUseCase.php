<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\WorkingDay;
use App\Features\Locations\Application\Support\BranchScheduleAuthorizer;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * The full 7-day week for a branch, with the default week filling any
 * weekday the branch has not configured yet — the settings screen always
 * shows all seven days.
 *
 * @return list<array{branch_id: int, weekday: int, is_open: bool, open_time: string|null, close_time: string|null}>
 */
class ListWorkingDaysUseCase
{
    public function __construct(
        private readonly BranchScheduleAuthorizer $authorizer,
    ) {}

    public function execute(User $actor, ?int $branchId): array
    {
        $resolvedBranchId = $this->authorizer->resolveBranchId($actor, $branchId);

        if ($resolvedBranchId === null) {
            abort(422, __('errors.working_days_belong_to_branch'));
        }

        $rows = WorkingDay::query()
            ->where('branch_id', $resolvedBranchId)
            ->get()
            ->keyBy('weekday');

        $week = [];

        foreach (range(0, 6) as $weekday) {
            $row = $rows->get($weekday);

            if ($row !== null) {
                $week[] = [
                    'branch_id' => $resolvedBranchId,
                    'weekday' => $weekday,
                    'is_open' => $row->is_open,
                    'open_time' => $row->open_time,
                    'close_time' => $row->close_time,
                ];
            } else {
                $week[] = array_merge(
                    ['branch_id' => $resolvedBranchId, 'weekday' => $weekday],
                    WorkingDay::defaultFor($weekday),
                );
            }
        }

        return $week;
    }
}
