<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Step extends Model
{
    protected $fillable = [
        'form_id',
        'step_number',
        'title',
        'description',
        'meta',
        'validation_rules',
        'is_visible',
    ];

    protected $casts = [
        'meta' => 'array',
        'validation_rules' => 'array',
        'is_visible' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updating(function (Step $step): void {
            if ($step->isDirty('form_id') && StepRule::query()
                ->where('step_id', $step->id)->orWhere('target_step_id', $step->id)
                ->orWhereHas('dependsOnField', fn ($query) => $query->where('step_id', $step->id))
                ->exists()) {
                throw ValidationException::withMessages(['form_id' => 'Remove the branching rules that use this step before moving it.']);
            }

            if ($step->isDirty('step_number')) {
                StepRule::ensureValidGraph($step->form_id, [$step->id => (int) $step->step_number]);
            }
        });
    }

    /** @return BelongsTo<Form, $this> */
    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /** @return HasMany<Field, $this> */
    public function fields(): HasMany
    {
        return $this->hasMany(Field::class)->orderBy('order');
    }

    /** @return HasMany<StepRule, $this> */
    public function branchingRules(): HasMany
    {
        return $this->hasMany(StepRule::class)->orderBy('order')->orderBy('id');
    }

    /**
     * Fields a rule on this step can read: skip rules run before the step is shown, jump rules after it is answered.
     *
     * @return Builder<Field>
     */
    public function branchFields(?string $action): Builder
    {
        return Field::query()->where('form_id', $this->form_id)
            ->whereHas('step', fn ($query) => $query->where('form_id', $this->form_id)
                ->where('step_number', $action === 'skip' ? '<' : '<=', $this->step_number));
    }

    /** @return Builder<self> */
    public function forwardSteps(): Builder
    {
        return self::where('form_id', $this->form_id)
            ->where('step_number', '>', $this->step_number)
            ->orderBy('step_number');
    }

    public function nextStep(): ?self
    {
        return $this->forwardSteps()->first();
    }

    public function previousStep(): ?self
    {
        return self::where('form_id', $this->form_id)
            ->where('step_number', '<', $this->step_number)
            ->orderByDesc('step_number')
            ->first();
    }

    public function isFirstStep(): bool
    {
        return ! self::where('form_id', $this->form_id)
            ->where('step_number', '<', $this->step_number)
            ->exists();
    }

    public function isLastStep(): bool
    {
        return ! self::where('form_id', $this->form_id)
            ->where('step_number', '>', $this->step_number)
            ->exists();
    }

    public function getIcon(): ?string
    {
        return $this->meta['icon'] ?? null;
    }

    public function setIcon(string $icon): void
    {
        $this->meta = array_merge($this->meta ?? [], ['icon' => $icon]);
        $this->save();
    }
}
