<?php

namespace App\Features\Locations\Application\UseCases;

use App\Features\Customers\Infrastructure\Persistence\Models\Holiday;
use App\Features\Locations\Application\Support\BranchScheduleAuthorizer;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

class DeleteHolidayUseCase
{
    public function __construct(
        private readonly BranchScheduleAuthorizer $authorizer,
    ) {}

    public function execute(User $actor, int $holidayId): void
    {
        $holiday = Holiday::query()->find($holidayId);

        if ($holiday === null) {
            abort(404);
        }

        // A global holiday belongs to no branch — only an admin may
        // delete it; a branch holiday is deleted by its own manager.
        if ($holiday->branch_id === null) {
            if ($actor->role !== UserRole::Admin) {
                abort(403, __('errors.unauthorized'));
            }
        } else {
            $this->authorizer->resolveBranchId($actor, $holiday->branch_id);
        }

        $holiday->delete();
    }
}
