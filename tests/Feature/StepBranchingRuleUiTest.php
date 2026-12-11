<?php

declare(strict_types=1);

use App\Filament\Resources\Forms\Pages\EditForm;
use App\Filament\Resources\Forms\RelationManagers\StepsRelationManager;
use App\Filament\Resources\Steps\Pages\EditStep;
use App\Filament\Resources\Steps\RelationManagers\BranchingRulesRelationManager;
use App\Filament\Resources\Steps\StepResource;
use App\Models\FieldType;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->form = $this->owner->forms()->create(['name' => 'Application']);
    $this->start = $this->form->steps()->create(['title' => 'Start', 'step_number' => 1]);
    $this->finish = $this->form->steps()->create(['title' => 'Finish', 'step_number' => 2]);
    $this->field = $this->form->fields()->create([
        'step_id' => $this->start->id,
        'field_type_id' => FieldType::create(['name' => 'text', 'component' => 'input'])->id,
        'label' => 'Route',
        'code' => 'route',
    ]);
    $this->manager = ['ownerRecord' => $this->start, 'pageClass' => EditStep::class];
    $this->jump = [
        'depends_on_field_id' => $this->field->id,
        'operator' => 'equals',
        'value' => 'express',
        'action' => 'jump_to',
        'target_step_id' => $this->finish->id,
        'order' => 2,
    ];
    $this->actingAs($this->owner);
});

test('the step editor lets the form owner create, edit and delete branching rules', function () {
    $this->get(StepResource::getUrl('edit', ['record' => $this->start]))
        ->assertOk()->assertSee('Branching Rules');

    $manager = Livewire::test(BranchingRulesRelationManager::class, $this->manager);
    $manager->callAction(TestAction::make('create')->table(), $this->jump)
        ->assertHasNoActionErrors();

    $rule = $this->start->branchingRules()->sole();
    expect($rule->depends_on_field_id)->toBe($this->field->id)
        ->and($rule->target_step_id)->toBe($this->finish->id)
        ->and($rule->value)->toBe('express')
        ->and($rule->order)->toBe(2);

    $manager->assertCanSeeTableRecords([$rule])
        ->callAction(TestAction::make('edit')->table($rule), [
            'operator' => 'empty',
            'order' => 1,
        ])->assertHasNoActionErrors();

    $rule->refresh();
    expect($rule->action)->toBe('jump_to')
        ->and($rule->operator)->toBe('empty')
        ->and($rule->target_step_id)->toBe($this->finish->id)
        ->and($rule->value)->toBeNull()
        ->and($rule->order)->toBe(1);

    $manager->callAction(TestAction::make('delete')->table($rule))
        ->assertCanNotSeeTableRecords([$rule]);
    expect($this->start->branchingRules()->exists())->toBeFalse();
});

test('a skip rule reads earlier answers and stores no target', function () {
    $finishManager = ['ownerRecord' => $this->finish, 'pageClass' => EditStep::class];
    Livewire::test(BranchingRulesRelationManager::class, $finishManager)
        ->callAction(TestAction::make('create')->table(), ['action' => 'skip'] + $this->jump)
        ->assertHasNoActionErrors();

    $rule = $this->finish->branchingRules()->sole();
    expect($rule->action)->toBe('skip')->and($rule->target_step_id)->toBeNull();

    $this->field->update(['step_id' => $this->finish->id]);
})->throws(ValidationException::class);

test('the branch editor enforces its form and forward target choices', function () {
    $other = $this->owner->forms()->create(['name' => 'Other form']);
    $outside = $other->steps()->create(['title' => 'Other destination', 'step_number' => 3]);
    $outsideField = $other->fields()->create([
        'step_id' => $outside->id,
        'field_type_id' => $this->field->field_type_id,
        'label' => 'Other field',
        'code' => 'other',
    ]);

    $manager = Livewire::test(BranchingRulesRelationManager::class, $this->manager);
    $manager->callAction(TestAction::make('create')->table(), [
        'depends_on_field_id' => $outsideField->id,
        'target_step_id' => $outside->id,
    ] + $this->jump)->assertHasActionErrors(['depends_on_field_id', 'target_step_id']);

    $manager->unmountAction()
        ->callAction(TestAction::make('create')->table(), ['target_step_id' => $this->start->id] + $this->jump)
        ->assertHasActionErrors(['target_step_id']);

    expect($this->start->branchingRules()->exists())->toBeFalse();
});

test('branch rule management is limited to the form owner and admins', function () {
    $this->actingAs(User::factory()->create());
    Livewire::test(BranchingRulesRelationManager::class, $this->manager)->assertForbidden();

    $this->actingAs(User::factory()->create(['is_admin' => true]));
    Livewire::test(BranchingRulesRelationManager::class, $this->manager)
        ->callAction(TestAction::make('create')->table(), $this->jump)
        ->assertHasNoActionErrors();
    expect($this->start->branchingRules()->count())->toBe(1);
});

test('the form editor preserves forward jumps when reordering steps', function () {
    $this->start->branchingRules()->create($this->jump);
    $extra = $this->form->steps()->create(['title' => 'Optional', 'step_number' => 3]);
    $manager = Livewire::test(StepsRelationManager::class, ['ownerRecord' => $this->form, 'pageClass' => EditForm::class]);

    $manager->call('reorderTable', [(string) $this->finish->id, (string) $this->start->id, (string) $extra->id]);
    expect($this->form->steps()->pluck('id')->all())->toBe([$this->start->id, $this->finish->id, $extra->id]);

    $manager->call('reorderTable', [(string) $extra->id, (string) $this->start->id, (string) $this->finish->id]);
    expect($this->form->steps()->pluck('id')->all())->toBe([$extra->id, $this->start->id, $this->finish->id]);
});
