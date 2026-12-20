<?php

namespace App\Features\Customers\Presentation\Http\Requests;

use App\Features\Customers\Domain\Enums\PickupMethod;
use App\Features\Customers\Domain\Enums\PickupTimeSlot;
use App\Features\Users\Domain\ValueObjects\PhoneNumber;
use App\Features\Users\Presentation\Http\Rules\PhoneNumberRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class StoreCustomerShipmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];
        if ($this->filled('recipient_phone')) {
            $merge['recipient_phone'] = PhoneNumber::normalize((string) $this->input('recipient_phone'));
        }
        if ($this->filled('recipient_alt_phone')) {
            $merge['recipient_alt_phone'] = PhoneNumber::normalize((string) $this->input('recipient_alt_phone'));
        }
        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'recipient_name' => ['required', 'string', 'max:255'],
            'recipient_phone' => ['required', 'string', new PhoneNumberRule],
            'recipient_alt_phone' => ['nullable', 'string', new PhoneNumberRule],
            'sender_branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'receiver_branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')],
            'pickup_branch' => ['nullable', 'string', 'max:255'],
            'pickup_branch_name' => ['nullable', 'string', 'max:255'],
            'pickup_method' => ['required', new Enum(PickupMethod::class)],
            'pickup_person' => ['nullable', 'string', 'max:255'],
            'pickup_address' => ['nullable', 'string', 'max:1000'],
            'pickup_area_name' => ['nullable', 'string', 'max:255'],
            'pickup_latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'pickup_longitude' => ['nullable', 'numeric', 'between:-180,180'],
            // Pickup city/district decide which branches see the
            // shipment in the pickup queue; required when the sender
            // asks for pickup from another address (for the registered
            // address they are derived from the profile server-side).
            'pickup_city_id' => [
                'nullable', 'integer', Rule::exists('cities', 'id'),
                Rule::requiredIf(fn (): bool => $this->input('pickup_method') === PickupMethod::AnotherAddress->value),
            ],
            'pickup_district_id' => [
                'nullable', 'integer',
                Rule::exists('districts', 'id')->where(
                    fn ($query) => $query->when(
                        $this->filled('pickup_city_id'),
                        fn ($q) => $q->where('city_id', $this->input('pickup_city_id')),
                    ),
                ),
                Rule::requiredIf(fn (): bool => $this->input('pickup_method') === PickupMethod::AnotherAddress->value),
            ],
            // Date only for home pickup; the time-slot feature was
            // removed (one period system-wide), so neither is required.
            'pickup_date' => ['nullable', 'date'],
            'pickup_slot' => ['nullable', new Enum(PickupTimeSlot::class)],
            'pickup_note' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'parcels' => ['required', 'array', 'min:1'],
            'parcels.*.type' => ['required_without:parcels.*.type_code', 'string', 'max:50'],
            'parcels.*.type_code' => ['required_without:parcels.*.type', 'string', 'max:50'],
            'parcels.*.description' => ['nullable', 'string', 'max:1000'],
            'parcels.*.item_count' => ['sometimes', 'integer', 'min:1', 'max:999'],
            // Accepted for older clients but IGNORED: the customer
            // never enters the actual weight. It is recorded later
            // by the courier / branch employee at receipt, and only
            // then is the price calculated.
            'parcels.*.weight' => ['sometimes', 'nullable', 'numeric', 'min:0.1', 'max:5000'],
            'parcels.*.is_fragile' => ['sometimes', 'boolean'],
            'parcels.*.has_chemicals' => ['sometimes', 'boolean'],
        ];
    }
}
