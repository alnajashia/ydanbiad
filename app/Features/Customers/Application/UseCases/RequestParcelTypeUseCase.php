<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Domain\Enums\ParcelTypeRequestStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\Customer;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeRequest;
use App\Features\Users\Infrastructure\Persistence\Models\User;
use Illuminate\Validation\ValidationException;

class RequestParcelTypeUseCase
{
    public function execute(User $actor, string $requestedName, ?string $description): ParcelTypeRequest
    {
        $customer = Customer::query()->where('user_id', $actor->id)->first();

        if ($customer === null) {
            abort(403, __('errors.unauthorized'));
        }

        $pendingExists = ParcelTypeRequest::query()
            ->where('customer_id', $customer->id)
            ->where('requested_name', $requestedName)
            ->where('status', ParcelTypeRequestStatus::Pending)
            ->exists();

        if ($pendingExists) {
            throw ValidationException::withMessages([
                'requested_name' => [__('errors.parcel_type_request_pending')],
            ]);
        }

        return ParcelTypeRequest::query()->create([
            'customer_id' => $customer->id,
            'requested_name' => $requestedName,
            'description' => $description,
            'status' => ParcelTypeRequestStatus::Pending,
        ]);
    }
}
