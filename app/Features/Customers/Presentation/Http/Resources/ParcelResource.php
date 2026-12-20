<?php

namespace App\Features\Customers\Presentation\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ParcelResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type_code' => $this->type_code,
            'description' => $this->description,
            'item_count' => $this->item_count,
            'weight' => $this->weight !== null ? (float) $this->weight : null,
            'is_fragile' => (bool) $this->is_fragile,
            'has_chemicals' => (bool) $this->has_chemicals,
            'sensitivity_level' => (int) $this->sensitivity_level,
            'verified_at' => $this->verified_at?->toAtomString(),
        ];
    }
}
