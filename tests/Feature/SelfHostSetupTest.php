<?php

declare(strict_types=1);

use App\Models\FieldType;
use App\Models\User;
use Database\Seeders\FieldTypeSeeder;

test('make-admin promotes an existing user', function () {
    $user = User::factory()->create(['email' => 'owner@example.com']);

    $this->artisan('flowform:make-admin', ['email' => 'owner@example.com'])->assertSuccessful();

    expect($user->fresh()->is_admin)->toBeTrue();
});

test('make-admin fails for an unknown email', function () {
    $this->artisan('flowform:make-admin', ['email' => 'nobody@example.com'])->assertFailed();
});

test('the field type seeder only seeds an empty table', function () {
    (new FieldTypeSeeder)->run();
    $count = FieldType::count();
    FieldType::where('name', 'paragraph')->delete();

    (new FieldTypeSeeder)->run();

    expect($count)->toBe(11)
        ->and(FieldType::count())->toBe(10);
});
