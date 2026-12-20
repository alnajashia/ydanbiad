<?php

namespace App\Features\Employees\Application\UseCases;

use App\Features\Employees\Application\Support\BranchRoster;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Infrastructure\Persistence\Models\User;

/**
 * Courier roster for the branch-manager console's assignment
 * dropdowns (Ahmed, 2026-12-17): the form must never ask for a raw
 * courier ID, so the console picks from active couriers by name and
 * phone instead. Membership follows the employee job as well as the
 * account role, scoped to the actor's branch (see BranchRoster) — a
 * «موصل» added from the employees page always appears here.
 */
class ListBranchManagerCouriersUseCase
{
    /**
     * @return list<array{id: int, full_name: string, phone: string}>
     */
    public function execute(?User $actor = null): array
    {
        return BranchRoster::activeStaffForRole(UserRole::Courier, $actor)
            ->map(fn (User $courier): array => [
                'id' => $courier->id,
                'full_name' => $courier->full_name,
                'phone' => $courier->phone,
            ])
            ->all();
    }
}
