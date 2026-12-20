<?php

namespace App\Features\Employees\Presentation\Http\Requests;

use App\Features\Users\Domain\Enums\Gender;
use App\Features\Users\Domain\Enums\IdentityType;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Presentation\Http\Rules\IdentityImageRule;
use App\Features\Users\Presentation\Http\Rules\PhoneNumberRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * One-step employee creation by a branch manager (Ahmed, 2026-12-17):
 * the manager fills the person's own data — name, phone, password,
 * identity — and picks a job from the catalog. The branch is always
 * the manager's own branch and the account role is derived from the
 * job server-side, so neither `role` nor a foreign `branch_id` may
 * be smuggled in: a branch manager can never create a customer, an
 * admin, or another branch manager from here.
 */
class StoreBranchEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => PhoneNumber::normalize((string) $this->input('phone'))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'full_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', new PhoneNumberRule, Rule::unique('users', 'phone')->whereNull('deleted_at')],
            'password' => ['required', 'string', 'min:8'],
            'gender' => ['required', new Enum(Gender::class)],
            'identity_type' => ['required', new Enum(IdentityType::class)],
            'identity_number' => ['required', 'string', 'max:100', Rule::unique('users', 'identity_number')->whereNull('deleted_at')],
            'identity_front_image' => ['required', new IdentityImageRule],
            'identity_back_image' => ['required', new IdentityImageRule],
            'identity_expiry_date' => ['required', 'date'],
            'job_id' => ['required_without:job_name', 'nullable', 'integer', Rule::exists('jobs', 'id')],
            'job_name' => ['required_without:job_id', 'nullable', 'string', 'max:255', Rule::exists('jobs', 'name')],
            'employee_number' => ['nullable', 'string', 'max:50', Rule::unique('employees', 'employee_number')],
            // Accepted only so a mismatch can be refused explicitly;
            // the employee always lands in the manager's own branch.
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            // The role is derived from the job — never chosen by the caller.
            'role' => ['prohibited'],
            'status' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.unique' => 'رقم الهاتف مسجل مسبقاً لحساب آخر.',
            'identity_number.unique' => 'رقم الهوية مسجل مسبقاً لحساب آخر.',
            'job_id.required_without' => 'اختر وظيفة الموظف.',
            'job_name.exists' => 'الوظيفة المختارة غير موجودة.',
            'role.prohibited' => 'لا يمكن تحديد دور الحساب؛ يُشتق من الوظيفة تلقائياً.',
        ];
    }
}
