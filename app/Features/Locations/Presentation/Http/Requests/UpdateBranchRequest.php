<?php

namespace App\Features\Locations\Presentation\Http\Requests;

use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Branch;
use App\Features\Locations\Presentation\Http\Rules\OneBranchPerDistrict;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Validator;

class UpdateBranchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $branchId = $this->route('branch');
        $cityId = $this->input('city_id') ?? Branch::query()->find($branchId)?->city_id;

        return array_merge([
            'name' => [
                'sometimes',
                'string',
                'max:255',
                Rule::unique('branches', 'name')->ignore($branchId),
            ],
            'status' => ['sometimes', 'nullable', new Enum(BranchStatus::class)],
            'address_details' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
            'city_id' => ['sometimes', 'required', 'integer', Rule::exists('cities', 'id')],
            'district_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('districts', 'id')->where('city_id', $cityId),
                // One branch per district only (Ahmed, 2026-12-23);
                // keeping the branch's own district stays allowed.
                new OneBranchPerDistrict($branchId !== null ? (int) $branchId : null),
            ],
            'manager_employee_id' => ['sometimes', 'nullable', 'integer', Rule::exists('employees', 'id')],
        ], ShipmentPermissionsRules::rules(required: false));
    }

    /**
     * A branch must end every edit belonging to a city and a
     * district (Ahmed, 2026-12-23): clearing either is refused by
     * the required rules above, and a legacy branch still missing
     * its district must be given one in the edit that touches it.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $branch = Branch::query()->find($this->route('branch'));
            if ($branch === null) {
                return;
            }

            $cityId = $this->has('city_id') ? $this->input('city_id') : $branch->city_id;
            $districtId = $this->has('district_id') ? $this->input('district_id') : $branch->district_id;

            if ($cityId === null || $cityId === '') {
                $validator->errors()->add('city_id', 'حدد المدينة التي ينتمي إليها الفرع؛ انتماء الفرع إلى مدينة ومديرية إجباري.');
            }

            if ($districtId === null || $districtId === '') {
                $validator->errors()->add('district_id', 'حدد المديرية التي ينتمي إليها الفرع؛ انتماء الفرع إلى مدينة ومديرية إجباري، ولا يمكن أن يكون في المديرية الواحدة أكثر من فرع واحد.');
            }
        });
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'city_id.required' => 'حدد المدينة التي ينتمي إليها الفرع؛ انتماء الفرع إلى مدينة ومديرية إجباري.',
            'district_id.required' => 'حدد المديرية التي ينتمي إليها الفرع؛ انتماء الفرع إلى مدينة ومديرية إجباري، ولا يمكن أن يكون في المديرية الواحدة أكثر من فرع واحد.',
            'district_id.exists' => 'المديرية المختارة لا تنتمي إلى المدينة المختارة؛ اختر مديرية من مديريات هذه المدينة.',
        ];
    }
}
