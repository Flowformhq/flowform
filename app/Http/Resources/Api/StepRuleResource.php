<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Models\StepRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StepRule */
class StepRuleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'depends_on_field_code' => $this->dependsOnField?->code,
            'operator' => $this->operator,
            'value' => $this->value,
            'action' => $this->action,
            'target_step_number' => $this->targetStep?->step_number,
            'order' => $this->order,
        ];
    }
}
