<?php

namespace App\Features\Users\Presentation\Http\Requests;

use App\Features\Users\Domain\Enums\Gender;
use App\Features\Users\Domain\Enums\IdentityType;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Presentation\Http\Rules\IdentityImageRule;
use App\Features\Users\Presentation\Http\Rules\PhoneNumberRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class RegisterRequest extends FormRequest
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
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'gender' => ['required', new Enum(Gender::class)],
            'identity_type' => ['required', new Enum(IdentityType::class)],
            'identity_number' => ['required', 'string', 'max:100', Rule::unique('users', 'identity_number')->whereNull('deleted_at')],
            'identity_front_image' => ['required', new IdentityImageRule],
            'identity_back_image' => ['required', new IdentityImageRule],
            'identity_expiry_date' => ['required', 'date'],
            // Phone verification token from POST /auth/phone/verify — the
            // phone must have been verified before registering.
            'phone_verification_token' => ['required', 'string', 'max:255'],
            // Normalized address: city/district by id (the district must
            // belong to the city) + the residence address text, stored as
            // the customer's current_address.
            'city_id' => ['nullable', 'integer', 'exists:cities,id', 'required_with:district_id'],
            'district_id' => ['nullable', 'integer', Rule::exists('districts', 'id')->where(
                fn ($query) => $query->where('city_id', $this->input('city_id')),
            )],
            'residence_address' => ['nullable', 'string', 'max:1000'],
            // Optional customer address fields from Flutter AddressScreen
            'current_address' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.unique' => 'رقم الهاتف مسجل مسبقاً في النظام، لا يمكنك إنشاء حساب جديد به. سجّل الدخول أو استخدم رقماً آخر.',
            'identity_number.unique' => 'رقم الهوية مسجل مسبقاً في النظام، لا يمكنك إنشاء حساب جديد به. تحقق من الرقم أو سجّل الدخول.',
            'password.min' => 'كلمة المرور قصيرة، يجب أن تكون 8 أحرف على الأقل.',
            'password.confirmed' => 'كلمتا المرور غير متطابقتين، أعد إدخالهما بنفس الشكل.',
            'identity_expiry_date.date' => 'تحقق من تاريخ انتهاء الهوية المدخل.',
        ];
    }
}
