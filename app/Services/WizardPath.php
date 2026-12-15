<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Field;
use App\Models\Form;
use App\Models\Step;
use App\Models\StepRule;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class WizardPath
{
    /** @var list<int> */
    public array $stepIds = [];

    /** @var array<string, mixed> */
    public array $answers = [];

    /** @var list<int> */
    public array $answerFieldIds = [];

    public ?Step $next = null;

    /** @var list<int> */
    public array $stepNumbers = [];

    private ?Step $current = null;

    /** @var array<string, string> */
    private array $missing = [];

    /** @var array<string, string> */
    private array $missingVisited = [];

    /**
     * Walks the branch path for the submitted answers. Steps in $history are visited while they still match the path;
     * later steps on the path are projected. Null history visits the whole path, as for a one-shot submission.
     *
     * @param  array<string, mixed>  $submitted
     * @param  list<int>|null  $history
     */
    public function __construct(Form $form, array $submitted, ?array $history = null)
    {
        $form->loadMissing(['steps.branchingRules', 'fields.conditions']);
        $steps = $form->steps->keyBy('id');
        $fieldsByStep = $form->fields->groupBy('step_id');
        $evaluator = new ConditionEvaluator;
        $resolver = new ConditionResolver($evaluator);
        $fields = collect();
        $visitedFieldIds = [];
        $values = [];
        $destination = null;
        $following = true;

        foreach ($steps as $step) {
            if ($destination !== null && $step->step_number < $destination->step_number) {
                continue;
            }

            $matches = fn (StepRule $rule): bool => $evaluator->evaluate($rule, $values[$rule->depends_on_field_id] ?? null);
            if ($step->branchingRules->where('action', 'skip')->contains($matches)) {
                continue;
            }

            $this->stepNumbers[] = $step->step_number;

            if ($following && $this->current && $history !== null && ($history[count($this->stepIds)] ?? null) !== $step->id) {
                $this->next = $step;
                $following = false;
            }

            foreach ($fieldsByStep->get($step->id, []) as $field) {
                $fields->put($field->id, $field);
                if ($following) {
                    $visitedFieldIds[$field->id] = true;
                }
            }

            if ($following) {
                $this->current = $step;
                $this->stepIds[] = $step->id;
            }

            $values = $this->visibleValues($fields, $submitted, $resolver);
            $jump = $step->branchingRules->first(fn (StepRule $rule): bool => $rule->action === 'jump_to'
                && $evaluator->evaluate($rule, $values[$rule->depends_on_field_id] ?? null));
            $destination = $jump ? $steps->get($jump->target_step_id) : null;
        }

        foreach ($fields as $field) {
            if (array_key_exists($field->id, $values)) {
                $this->answers[$field->code] = $values[$field->id];
                $this->answerFieldIds[] = $field->id;
            }

            $state = $resolver->resolveValues($field, $values);
            if ($state->isVisible && $state->isRequired && blank($values[$field->id] ?? null)) {
                $this->missing[$field->code] = "The {$field->label} field is required.";
                if (isset($visitedFieldIds[$field->id])) {
                    $this->missingVisited[$field->code] = $this->missing[$field->code];
                }
            }
        }
    }

    public function currentStepNumber(): int
    {
        return $this->current->step_number ?? 1;
    }

    public function validateVisited(): void
    {
        if ($this->missingVisited !== []) {
            throw ValidationException::withMessages($this->missingVisited);
        }
    }

    public function validateRequired(): void
    {
        if ($this->missing !== []) {
            throw ValidationException::withMessages($this->missing);
        }
    }

    /**
     * @param  Collection<int, Field>  $fields
     * @param  array<string, mixed>  $submitted
     * @return array<int, mixed>
     */
    private function visibleValues(Collection $fields, array $submitted, ConditionResolver $resolver): array
    {
        $values = [];
        foreach ($fields as $field) {
            if (array_key_exists($field->code, $submitted)) {
                $values[$field->id] = $submitted[$field->code];
            }
        }

        $pending = $values;
        $resolved = [];
        while ($pending !== []) {
            $previous = $pending;
            foreach ($pending as $id => $answer) {
                $field = $fields[$id];
                $dependencies = $field->conditions->whereIn('action', ['show', 'hide'])->pluck('depends_on_field_id');
                if ($dependencies->contains(fn (int $dependency): bool => isset($pending[$dependency]))) {
                    continue;
                }

                if ($resolver->resolveValues($field, $resolved)->isVisible) {
                    $resolved[$id] = $answer;
                }
                unset($pending[$id]);
            }

            if ($pending === $previous) {
                // For circular visibility conditions, only retain answers that stay visible after pruning.
                $resolved += $pending;
                do {
                    $before = $resolved;
                    $resolved = array_filter($resolved, fn (int $id): bool => $resolver->resolveValues($fields[$id], $before)->isVisible, ARRAY_FILTER_USE_KEY);
                } while ($resolved !== $before);

                break;
            }
        }

        return $resolved;
    }
}
