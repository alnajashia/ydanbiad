<?php

namespace App\Features\Audit\Presentation\Http\Resources;

use App\Features\Audit\Infrastructure\Persistence\Models\ActivityLog;
use App\Features\Permissions\Application\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin ActivityLog
 */
class ActivityLogResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // is_protected is visible only to a system admin with an
        // explicit permissions.manage grant — including inside
        // audit old/new values, where a protection change would
        // otherwise leak to every activity-log viewer.
        $canSeeProtection = app(PermissionService::class)->canUseUserProtection($request->user());

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'actor_name' => $this->user?->full_name,
            'actor_phone' => $this->user?->phone,
            'actor_role' => $this->actor_role,
            'action' => $this->action,
            'auditable_type' => $this->auditable_type,
            'auditable_id' => $this->auditable_id,
            'table_name' => $this->table_name,
            'old_values' => $canSeeProtection ? $this->old_values : $this->withoutProtection($this->old_values),
            'new_values' => $canSeeProtection ? $this->new_values : $this->withoutProtection($this->new_values),
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'created_at' => $this->created_at,
        ];
    }

    /**
     * @param  mixed  $values
     * @return mixed
     */
    private function withoutProtection($values)
    {
        if (! is_array($values)) {
            return $values;
        }

        unset($values['is_protected']);

        foreach ($values as $key => $value) {
            if (is_array($value)) {
                $values[$key] = $this->withoutProtection($value);
            }
        }

        return $values;
    }
}
