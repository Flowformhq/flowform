<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Field;
use App\Models\Submission;

class ConditionResolver
{
    public function __construct(
        private readonly ConditionEvaluator $evaluator,
    ) {}

    public function resolve(Field $field, Submission $submission): FieldState
    {
        return $this->resolveValues($field, $submission->values->pluck('value', 'field_id')->all());
    }

    /** @param array<int, mixed> $values */
    public function resolveValues(Field $field, array $values): FieldState
    {
        $visible = true;
        $required = $field->is_required;

        foreach ($field->conditions as $condition) {
            if (! $this->evaluator->evaluate($condition, $values[$condition->depends_on_field_id] ?? null)) {
                continue;
            }

            match ($condition->action) {
                'show' => $visible = true,
                'hide' => $visible = false,
                'require' => $required = true,
                default => null,
            };
        }

        return new FieldState($visible, $visible ? $required : $field->is_required);
    }
}
