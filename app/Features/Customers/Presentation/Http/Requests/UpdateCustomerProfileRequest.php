<?php

namespace App\Features\Customers\Presentation\Http\Requests;

use App\Features\Users\Domain\Enums\Gender;
use App\Features\Users\Domain\Enums\IdentityType;
use App\Features\Users\Presentation\Http\Rules\IdentityImageRule;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

/**
 * The customer editing his OWN account (Ahmed, 2026-12-23: «من
 * يستطيع تعديل حساب العميل هو العميل نفسه… قبل ان يوافق مدير
 * النظام على حساب العميل فان العميل يستطيع تعديل حسابه كيفما
 * شاء»): his personal fields plus his customer record
 * (city/district/address). Role, status and protection are never
 * his to set; the phone stays on its OTP-verified path
 * (POST /customer/phone/*), and the password on POST /me/password.
 */
class UpdateCustomerProfileRequest extends UpdateCustomerRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $userId = $this->user()?->id;

        return array_merge(parent::rules(), [
            'full_name' => ['sometimes', 'string', 'max:255'],
            'gender' => ['sometimes', 'nullable', new Enum(Gender::class)],
            'identity_type' => ['sometimes', 'nullable', new Enum(IdentityType::class)],
            'identity_number' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('users', 'identity_number')->ignore($userId)->whereNull('deleted_at')],
            'identity_front_image' => ['sometimes', 'nullable', new IdentityImageRule],
            'identity_back_image' => ['sometimes', 'nullable', new IdentityImageRule],
            'identity_expiry_date' => ['sometimes', 'nullable', 'date'],
            'role' => ['prohibited'],
            'status' => ['prohibited'],
            'is_protected' => ['prohibited'],
            'account_verified_at' => ['prohibited'],
        ]);
    }
}
