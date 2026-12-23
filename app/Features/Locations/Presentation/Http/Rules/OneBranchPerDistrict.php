<?php

namespace App\Features\Locations\Presentation\Http\Rules;

use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Customers\Infrastructure\Persistence\Models\District;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Ahmed's rule (2026-12-23): one branch per district only —
 * «فرع واحد لكل مديرية فقط، ولا يوجد أكثر من فرع في نفس المديرية».
 *
 * Every existing branch row counts, whatever its status: an
 * inactive/suspended branch is still the district's branch (and
 * reactivating it must never create a second one). Branches have
 * no soft delete, so a deleted branch frees its district. City
 * and district are mandatory for a branch (same day, later
 * order), and a unique index on branches.district_id now backs
 * this rule in the database too — Ahmed confirmed he never added
 * two branches in one district. This rule stays for the plain
 * Arabic message naming the district and its existing branch.
 */
class OneBranchPerDistrict implements ValidationRule
{
    public function __construct(
        private readonly ?int $ignoreBranchId = null,
    ) {}

    /**
     * @param  Closure(string): void  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        // Editing a branch while keeping its own district never
        // creates a new violation — even if a legacy duplicate
        // already shares that district, the edit itself succeeds;
        // only moving INTO an occupied district is refused.
        if ($this->ignoreBranchId !== null
            && Branch::query()->whereKey($this->ignoreBranchId)->where('district_id', (int) $value)->exists()) {
            return;
        }

        $existing = Branch::query()
            ->where('district_id', (int) $value)
            ->when($this->ignoreBranchId !== null, fn ($q) => $q->whereKeyNot($this->ignoreBranchId))
            ->first();

        if ($existing === null) {
            return;
        }

        $districtName = District::query()->whereKey((int) $value)->value('name_ar');

        $fail(
            'مديرية «'.($districtName ?? 'المختارة').'» فيها فرع قائم بالفعل هو «'.$existing->name
            .'»، ولا يمكن أن يكون في المديرية الواحدة أكثر من فرع واحد. اختر مديرية أخرى لا فرع فيها.'
        );
    }
}
