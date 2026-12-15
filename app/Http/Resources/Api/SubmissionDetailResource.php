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
        $path = $this->form->steps->isNotEmpty() ? $this->branchPath() : null;

        return [
            'uuid' => $this->uuid,
            'status' => $this->status,
            'current_step' => $this->current_step,
            'progress_percentage' => $this->progressPercentage(),
            'step_path' => $path->stepNumbers ?? [],
            'is_last_step' => $path?->next === null,
            'meta' => $this->meta,
            'values' => $values,
            'created_at' => $this->created_at,
        ];
    }
}
