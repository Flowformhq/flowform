<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\ConditionEvaluator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StepRule extends Model
{
    public const ACTIONS = ['skip', 'jump_to'];

    protected $fillable = [
        'step_id', 'depends_on_field_id', 'operator', 'value', 'action', 'target_step_id', 'order',
    ];

    protected $attributes = ['order' => 0];

    protected static function booted(): void
    {
        static::saving(function (StepRule $rule): void {
            $step = $rule->step()->first();
            if (! $step) {
                throw ValidationException::withMessages(['step_id' => 'Choose an existing step.']);
            }

            Validator::make($rule->getAttributes(), [
                'depends_on_field_id' => ['required', 'integer'],
                'operator' => ['required', Rule::in(ConditionEvaluator::OPERATORS)],
                'value' => ['nullable', 'required_unless:operator,empty,not_empty', 'string', 'max:255'],
                'action' => ['required', Rule::in(self::ACTIONS)],
                'target_step_id' => ['nullable', 'required_if:action,jump_to', 'prohibited_if:action,skip', 'integer'],
                'order' => ['required', 'integer', 'min:0'],
            ])->validate();

            if (! $step->branchFields($rule->action)->whereKey($rule->depends_on_field_id)->exists()) {
                throw ValidationException::withMessages(['depends_on_field_id' => $rule->action === 'skip'
                    ? 'A skip rule must use a field from an earlier step of this form.'
                    : 'A jump rule must use a field from this step or an earlier step of this form.']);
            }

            if ($rule->action === 'jump_to' && ! $step->forwardSteps()->whereKey($rule->target_step_id)->exists()) {
                throw ValidationException::withMessages(['target_step_id' => 'Choose a later step on this form.']);
            }
        });
    }

    /** @return BelongsTo<Step, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(Step::class);
    }

    /** @return BelongsTo<Field, $this> */
    public function dependsOnField(): BelongsTo
    {
        return $this->belongsTo(Field::class, 'depends_on_field_id');
    }

    /** @return BelongsTo<Step, $this> */
    public function targetStep(): BelongsTo
    {
        return $this->belongsTo(Step::class, 'target_step_id');
    }

    /**
     * Rejects step or field changes that would leave a rule reading an answer the path has not collected yet,
     * or a jump that no longer points forward.
     *
     * @param  array<int, int>  $positions  step id => new step number
     * @param  array<int, int|null>  $fieldSteps  field id => new step id
     */
    public static function ensureValidGraph(int $formId, array $positions = [], array $fieldSteps = []): void
    {
        $numbers = array_replace(Step::where('form_id', $formId)->pluck('step_number', 'id')->all(), $positions);
        $rules = self::query()->whereIn('step_id', array_keys($numbers))->with('dependsOnField')->get();

        foreach ($rules as $rule) {
            $source = $numbers[$rule->step_id];
            $fieldStepId = array_key_exists($rule->depends_on_field_id, $fieldSteps)
                ? $fieldSteps[$rule->depends_on_field_id]
                : $rule->dependsOnField?->step_id;
            $answeredAt = $numbers[$fieldStepId] ?? null;

            if ($answeredAt === null || $answeredAt > $source || ($rule->action === 'skip' && $answeredAt === $source)) {
                throw ValidationException::withMessages(['step_number' => 'A branching rule would depend on a field that is answered later.']);
            }

            if ($rule->action === 'jump_to' && ($numbers[$rule->target_step_id] ?? 0) <= $source) {
                throw ValidationException::withMessages(['step_number' => 'Each jump must point to a later step.']);
            }
        }
    }
}
