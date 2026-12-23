<?php

namespace App\Features\Locations\Presentation\Http\Requests;

use App\Features\Customers\Domain\Enums\BranchStatus;
use App\Features\Locations\Presentation\Http\Rules\OneBranchPerDistrict;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class StoreBranchRequest extends FormRequest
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
        return array_merge([
            'name' => ['required', 'string', 'max:255', Rule::unique('branches', 'name')],
            'status' => ['nullable', new Enum(BranchStatus::class)],
            'address_details' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'city_id' => ['required', 'integer', Rule::exists('cities', 'id')],
            // A branch MUST belong to a city and a district of that
            // city (Ahmed, 2026-12-23) — neither is optional.
            'district_id' => [
                'required',
                'integer',
                Rule::exists('districts', 'id')->where('city_id', $this->input('city_id')),
                // One branch per district only (Ahmed, 2026-12-23).
                new OneBranchPerDistrict,
            ],
            'manager_employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')],
        ], ShipmentPermissionsRules::rules(required: false));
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
