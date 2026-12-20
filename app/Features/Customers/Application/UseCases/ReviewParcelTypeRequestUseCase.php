<?php

namespace App\Features\Customers\Application\UseCases;

use App\Features\Customers\Domain\Enums\ParcelTypeRequestStatus;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeModel;
use App\Features\Customers\Infrastructure\Persistence\Models\ParcelTypeRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin review of a customer parcel-type request. Approving records the
 * decision AND adds the name to the parcel_types catalog, so the new
 * type is immediately usable in shipment creation (the reference
 * endpoint lists it). Rejecting only records the decision.
 */
class ReviewParcelTypeRequestUseCase
{
    public function approve(int $requestId): ParcelTypeRequest
    {
        $request = $this->pendingRequest($requestId);

        $request->update(['status' => ParcelTypeRequestStatus::Approved]);
        $this->addToCatalog($request);

        return $request->fresh();
    }

    public function reject(int $requestId): ParcelTypeRequest
    {
        $request = $this->pendingRequest($requestId);

        $request->update(['status' => ParcelTypeRequestStatus::Rejected]);

        return $request->fresh();
    }

    private function pendingRequest(int $requestId): ParcelTypeRequest
    {
        $request = ParcelTypeRequest::query()->find($requestId);

        if ($request === null) {
            abort(404);
        }

        if ($request->status !== ParcelTypeRequestStatus::Pending) {
            throw ValidationException::withMessages([
                'status' => [__('errors.request_already_reviewed')],
            ]);
        }

        return $request;
    }

    private function addToCatalog(ParcelTypeRequest $request): void
    {
        $code = Str::slug($request->requested_name, '_');

        // Arabic names slug to an empty string — fall back to a stable
        // per-request code instead of inventing a transliteration.
        if ($code === '') {
            $code = 'custom_'.$request->id;
        }

        $suffix = 1;

        while (ParcelTypeModel::query()->where('code', $code)->exists()) {
            $suffix++;
            $code = Str::slug($request->requested_name, '_').'_'.$suffix;

            if ($code === '_'.$suffix) {
                $code = 'custom_'.$request->id.'_'.$suffix;
            }
        }

        ParcelTypeModel::query()->firstOrCreate(['code' => $code], [
            'name_ar' => $request->requested_name,
            'name_en' => $request->requested_name,
        ]);
    }
}
