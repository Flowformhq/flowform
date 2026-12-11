<?php

declare(strict_types=1);

use App\Models\FieldType;
use App\Models\Form;
use App\Models\StepRule;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->form = Form::create(['name' => 'Application']);
    $this->start = $this->form->steps()->create(['title' => 'Start', 'step_number' => 1]);
    $this->finish = $this->form->steps()->create(['title' => 'Finish', 'step_number' => 3]);
    $this->other = Form::create(['name' => 'Other']);
    $outside = $this->other->steps()->create(['title' => 'Foreign', 'step_number' => 5]);
    $attributes = ['code' => 'route', 'label' => 'Route', 'field_type_id' => FieldType::create(['name' => 'text', 'component' => 'input'])->id];
    $this->field = $this->form->fields()->create($attributes + ['step_id' => $this->start->id]);
    $this->foreignField = $this->other->fields()->create($attributes + ['step_id' => $outside->id]);
    $this->jump = [
        'step_id' => $this->start->id,
        'depends_on_field_id' => $this->field->id,
        'operator' => 'equals',
        'value' => 'short',
        'action' => 'jump_to',
        'target_step_id' => $this->finish->id,
    ];
});

test('step rules reject invalid dependencies, targets and expressions', function (string $invalid) {
    $changes = match ($invalid) {
        'foreign field' => ['depends_on_field_id' => $this->foreignField->id],
        'foreign target' => ['target_step_id' => $this->foreignField->step_id],
        'backward jump' => ['step_id' => $this->finish->id, 'target_step_id' => $this->start->id],
        'self jump' => ['target_step_id' => $this->start->id],
        'skip reading its own step' => ['action' => 'skip', 'target_step_id' => null],
        'jump reading a later step' => ['depends_on_field_id' => $this->form->fields()->create(['code' => 'later', 'label' => 'Later', 'field_type_id' => $this->field->field_type_id, 'step_id' => $this->finish->id])->id],
        'missing target' => ['target_step_id' => null],
        'skip with target' => ['action' => 'skip'],
        'unknown operator' => ['operator' => 'never'],
        default => ['action' => 'restart'],
    };

    expect(fn () => StepRule::create($changes + $this->jump))->toThrow(ValidationException::class);
})->with(['foreign field', 'foreign target', 'backward jump', 'self jump', 'skip reading its own step', 'jump reading a later step', 'missing target', 'skip with target', 'unknown operator', 'unknown action']);

test('editing a rule or its referenced records preserves the branch graph', function () {
    $rule = StepRule::create($this->jump);
    expect(fn () => $rule->update(['target_step_id' => $this->start->id]))->toThrow(ValidationException::class)
        ->and(fn () => $this->finish->update(['step_number' => 0]))->toThrow(ValidationException::class)
        ->and(fn () => $this->start->update(['step_number' => 4]))->toThrow(ValidationException::class)
        ->and(fn () => $this->finish->refresh()->update(['form_id' => $this->other->id]))->toThrow(ValidationException::class)
        ->and(fn () => $this->field->update(['form_id' => $this->other->id]))->toThrow(ValidationException::class)
        ->and(fn () => $this->field->refresh()->update(['step_id' => $this->finish->id]))->toThrow(ValidationException::class)
        ->and(fn () => $this->form->reorderSteps([$this->finish->id, $this->start->id]))->toThrow(ValidationException::class)
        ->and($this->form->steps()->pluck('step_number')->all())->toBe([1, 3]);

    $this->form->reorderSteps([$this->start->id, $this->finish->id]);
    expect($rule->fresh()->targetStep->step_number)->toBe(2);

    $this->finish->refresh()->delete();
    expect(StepRule::count())->toBe(0);
});
