<?php

namespace App\Features\Users\Infrastructure\Persistence\Models;

use App\Features\Audit\Infrastructure\Support\HasAuditColumns;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Employees\Infrastructure\Persistence\Models\Employee;
use App\Features\Users\Domain\Enums\Gender;
use App\Features\Users\Domain\Enums\IdentityType;
use App\Features\Users\Domain\Enums\UserRole;
use App\Features\Users\Domain\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'full_name',
    'phone',
    'password',
    'gender',
    'status',
    'identity_type',
    'identity_number',
    'identity_front_image',
    'identity_back_image',
    'identity_expiry_date',
    'account_verified_at',
    'role',
    'is_protected',
    'created_by',
    'updated_by',
])]
#[Hidden(['password', 'remember_token', 'is_protected'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasAuditColumns, HasFactory, Notifiable, SoftDeletes;

    /**
     * Create a new factory instance for the model.
     */
    protected static function newFactory(): UserFactory
    {
        return UserFactory::new();
    }

    /**
     * Get the customer profile for the user.
     */
    public function customer(): HasOne
    {
        return $this->hasOne(Customer::class);
    }

    /**
     * Get the employee profile for the user.
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /** See UserEntity::isPendingCustomerApproval (2026-12-23). */
    public function isPendingCustomerApproval(): bool
    {
        return $this->role === UserRole::Customer
            && $this->status !== UserStatus::Active
            && $this->account_verified_at === null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gender' => Gender::class,
            'status' => UserStatus::class,
            'identity_type' => IdentityType::class,
            'identity_expiry_date' => 'date',
            'account_verified_at' => 'datetime',
            'role' => UserRole::class,
            'is_protected' => 'boolean',
            'password' => 'hashed',
        ];
    }
}
