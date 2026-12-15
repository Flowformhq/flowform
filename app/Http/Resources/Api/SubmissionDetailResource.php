<?php

declare(strict_types=1);

namespace App\Http\Resources\Api;

use App\Models\Submission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Submission */
class SubmissionDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Build field_code => value map from loaded values
        $values = $this->values->mapWithKeys(function ($submissionValue) {
            return [$submissionValue->field->code => $submissionValue->value];
        });
        $hasSteps = $this->form->steps->isNotEmpty();
        $path = $hasSteps && $this->status === 'draft' ? $this->branchPath() : null;
        $position = $path ? array_search($this->current_step, $path->stepNumbers, true) : false;

        return [
            'uuid' => $this->uuid,
            'status' => $this->status,
            'current_step' => $this->current_step,
            'progress_percentage' => $position === false
                ? $this->progressPercentage()
                : (int) round(($position + 1) / count($path->stepNumbers) * 100),
            'step_path' => $path ? $path->stepNumbers : ($hasSteps ? null : []),
            'is_last_step' => $path ? $path->next === null : ($hasSteps ? null : true),
            'meta' => $this->meta,
            'values' => $values,
            'created_at' => $this->created_at,
        ];
    }
}
