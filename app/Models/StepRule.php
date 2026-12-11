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

            if (! $step->branchFields()->whereKey($rule->depends_on_field_id)->exists()) {
                throw ValidationException::withMessages(['depends_on_field_id' => 'Choose a field on this form.']);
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

    /** @param array<int, int> $positions */
    public static function ensureForwardJumps(array $positions): void
    {
        $changed = array_keys($positions);
        $jumps = self::query()->whereNotNull('target_step_id')
            ->where(fn ($query) => $query->whereIn('step_id', $changed)->orWhereIn('target_step_id', $changed))
            ->with(['step', 'targetStep'])
            ->get();

        foreach ($jumps as $jump) {
            $source = $positions[$jump->step_id] ?? $jump->step->step_number;
            $target = $positions[$jump->target_step_id] ?? $jump->targetStep->step_number;
            if ($target <= $source) {
                throw ValidationException::withMessages(['step_number' => 'Each jump must point to a later step.']);
            }
        }
    }
}
