<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Field extends Model
{
    protected $fillable = [
        'form_id',
        'step_id',
        'field_type_id',
        'code',
        'label',
        'placeholder',
        'description',
        'is_required',
        'is_repeatable',
        'default_value',
        'validation_rules',
        'config',
        'order',
    ];

    protected $casts = [
        'is_required' => 'boolean',
        'is_repeatable' => 'boolean',
        'validation_rules' => 'array',
        'config' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function (Field $field): void {
            if (! $field->isDirty(['form_id', 'step_id']) || ! StepRule::where('depends_on_field_id', $field->id)->exists()) {
                return;
            }

            if ($field->isDirty('form_id') || ! $field->step()->where('form_id', $field->form_id)->exists()) {
                throw ValidationException::withMessages(['form_id' => 'A branching rule uses this field on its current form.']);
            }

            StepRule::ensureValidGraph($field->form_id, [], [$field->id => $field->step_id]);
        });
    }

    public function form(): BelongsTo
    {
        return $this->belongsTo(Form::class);
    }

    /** @return BelongsTo<Step, $this> */
    public function step(): BelongsTo
    {
        return $this->belongsTo(Step::class);
    }

    /** @return BelongsTo<FieldType, $this> */
    public function fieldType(): BelongsTo
    {
        return $this->belongsTo(FieldType::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(FieldOption::class)->orderBy('order');
    }

    /** @return HasMany<Condition, $this> */
    public function conditions(): HasMany
    {
        return $this->hasMany(Condition::class)->orderBy('id');
    }

    public function dependsOnConditions(): HasMany
    {
        return $this->hasMany(Condition::class, 'depends_on_field_id');
    }

    public function submissionValues(): HasMany
    {
        return $this->hasMany(SubmissionValue::class);
    }
}
