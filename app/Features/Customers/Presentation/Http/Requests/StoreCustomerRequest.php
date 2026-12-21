<?php

namespace App\Features\Customers\Presentation\Http\Requests;

use App\Features\Permissions\Application\Services\PermissionService;
use App\Features\Users\Domain\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        // An admin creating a customer record for someone else needs
        // users.create effectively held (explicit deny blocks him);
        // checked here so it precedes validation like route
        // permission middleware does everywhere else.
        $user = $this->user();
        $targetUserId = $this->input('user_id');

        if ($user?->role === UserRole::Admin
            && ($targetUserId === null || (int) $targetUserId !== (int) $user->id)) {
            return app(PermissionService::class)->has($user, 'users.create');
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id'),
                Rule::unique('customers', 'user_id'),
            ],
            'city_id' => ['nullable', 'integer', Rule::exists('cities', 'id')],
            'district_id' => ['nullable', 'integer', Rule::exists('districts', 'id')],
            'current_address' => ['nullable', 'string', 'max:1000'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
        ];
    }
}
