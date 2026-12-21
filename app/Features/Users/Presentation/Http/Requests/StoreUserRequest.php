<?php

namespace App\Features\Users\Presentation\Http\Requests;

use App\Features\Users\Domain\Enums\Gender;
use App\Features\Users\Domain\Enums\IdentityType;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Presentation\Http\Rules\IdentityImageRule;
use App\Features\Users\Presentation\Http\Rules\PhoneNumberRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class StoreUserRequest extends FormRequest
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
            'status' => ['nullable', new Enum(UserStatus::class)],
            'identity_type' => ['required', new Enum(IdentityType::class)],
            'identity_number' => ['required', 'string', 'max:100', Rule::unique('users', 'identity_number')->whereNull('deleted_at')],
            'identity_front_image' => ['required', new IdentityImageRule],
            'identity_back_image' => ['required', new IdentityImageRule],
            'identity_expiry_date' => ['required', 'date'],
            'account_verified_at' => ['nullable', 'date'],
            'role' => ['nullable', new Enum(UserRole::class)],
            'is_protected' => ['sometimes', 'boolean'],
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
        ];
    }
}
