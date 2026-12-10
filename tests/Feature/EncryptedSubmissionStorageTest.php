<?php

declare(strict_types=1);

use App\Models\Form;
use App\Models\Submission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

/**
 * Regression for #139: encrypted submissions store a Crypt base64
 * payload in submissions.data. That only works if `data` is not a
 * strict `json` column (Postgres/MySQL). Run suite on Postgres to
 * prove the fix; on SQLite this passes both before and after.
 */
uses(RefreshDatabase::class);

test('encrypted submission round-trips through storage', function (): void {
    $form = Form::forceCreate([
        'title' => 'Encrypted form',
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
    $form = Form::forceCreate([
        'title' => 'Plain form',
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