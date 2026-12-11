<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Condition;
use App\Models\StepRule;

class ConditionEvaluator
{
    public const OPERATORS = ['equals', 'not_equals', 'contains', 'greater_than', 'less_than', 'in', 'not_in', 'empty', 'not_empty'];

    public function evaluate(Condition|StepRule $condition, mixed $submissionValue): bool
    {
        if ($submissionValue !== null && ! is_string($submissionValue)) {
            $submissionValue = is_array($submissionValue) && $submissionValue === [] ? null : json_encode($submissionValue, JSON_THROW_ON_ERROR);
        }

        return match ($condition->operator) {
            'equals' => $submissionValue === $condition->value,
            'not_equals' => $submissionValue !== $condition->value,
            'contains' => str_contains((string) $submissionValue, (string) $condition->value),
            'greater_than' => $this->compareNumeric($submissionValue, $condition->value, '>'),
            'less_than' => $this->compareNumeric($submissionValue, $condition->value, '<'),
            'in' => in_array($submissionValue, $this->parseList($condition->value), true),
            'not_in' => ! in_array($submissionValue, $this->parseList($condition->value), true),
            'empty' => $submissionValue === null || $submissionValue === '',
            'not_empty' => $submissionValue !== null && $submissionValue !== '',
            default => false,
        };
    }

    private function compareNumeric(?string $a, ?string $b, string $op): bool
    {
        if (! is_numeric($a) || ! is_numeric($b)) {
            return false;
        }

        return $op === '>' ? (float) $a > (float) $b : (float) $a < (float) $b;
    }

    private function parseList(?string $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        return array_map('trim', explode(',', $value));
    }
}
