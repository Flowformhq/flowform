<?php

declare(strict_types=1);

use App\Models\Form;
use App\Models\Submission;
use Illuminate\Support\Str;

test('encrypted submission round-trips through storage', function (): void {
    $form = Form::create([
        'name' => 'Encrypted form',
        'slug' => 'encrypted-'.Str::random(8),
        'is_encrypted' => true,
    ]);

    $submission = new Submission([
        'form_id' => $form->id,
        'status' => 'completed',
        'current_step' => 1,
        'data' => ['field_code' => 'secret-answer'],
    ]);
    $submission->setRelation('form', $form);
    $submission->save();

    $fresh = Submission::query()->findOrFail($submission->id);
    expect($fresh->data['field_code'])->toBe('secret-answer')
        ->and($fresh->is_encrypted)->toBeTrue();
});

test('plaintext submission still round-trips', function (): void {
    $form = Form::create([
        'name' => 'Plain form',
        'slug' => 'plain-'.Str::random(8),
        'is_encrypted' => false,
    ]);

    $submission = new Submission([
        'form_id' => $form->id,
        'status' => 'completed',
        'current_step' => 1,
        'data' => ['field_code' => 'public-answer'],
    ]);
    $submission->setRelation('form', $form);
    $submission->save();

    $fresh = Submission::query()->findOrFail($submission->id);
    expect($fresh->data['field_code'])->toBe('public-answer');
});