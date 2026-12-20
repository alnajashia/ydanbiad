<?php

namespace App\Features\Customers\Presentation\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyCustodyCodeRequest extends FormRequest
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
        return [
            'code' => ['required', 'string', 'min:4', 'max:32'],
            // Actual weight in kg, recorded by the courier at pickup
            // or the branch employee at receipt. Optional: without it
            // the weight and price stay unknown (null) until weighed.
            'actual_weight' => ['nullable', 'numeric', 'min:0.01', 'max:50000'],
        ];
    }
}
