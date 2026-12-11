<?php

declare(strict_types=1);

use App\Filament\Resources\Forms\Pages\EditForm;
use App\Models\Form;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

test('the form editor loads and updates the signing secret without exposing it in form data exports', function () {
    $owner = User::factory()->create();
    $form = Form::create(['user_id' => $owner->id, 'name' => 'Signed', 'webhook_secret' => 'original-key']);

    $this->actingAs($owner);
    $editor = Livewire::test(EditForm::class, ['record' => $form->getKey()])
        ->assertSet('data.webhook_secret', 'original-key')
        ->fillForm(['name' => 'Renamed'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($form->refresh()->webhook_secret)->toBe('original-key')
        ->and($form->toArray())->not->toHaveKey('webhook_secret');

    $editor->fillForm(['webhook_secret' => 'replacement-key'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Crypt::decryptString($form->refresh()->getRawOriginal('webhook_secret')))->toBe('replacement-key');
});

test('the migration encrypts legacy signing secrets once and restores the plaintext on rollback', function () {
    $legacy = Form::create(['name' => 'Legacy']);
    $encrypted = Form::create(['name' => 'Already encrypted']);
    $unset = Form::create(['name' => 'Unsigned']);
    $secret = str_repeat('a', 255);
    $ciphertext = Crypt::encryptString('existing-key');
    DB::table('forms')->where('id', $legacy->id)->update(['webhook_secret' => $secret]);
    DB::table('forms')->where('id', $encrypted->id)->update(['webhook_secret' => $ciphertext]);

    $migration = require database_path('migrations/2026_12_10_213411_encrypt_form_webhook_secrets.php');
    $migration->up();
    $converted = $legacy->refresh()->getRawOriginal('webhook_secret');
    expect(Schema::getColumnType('forms', 'webhook_secret'))->toBe('text')
        ->and(Crypt::decryptString($converted))->toBe($secret)
        ->and($encrypted->refresh()->getRawOriginal('webhook_secret'))->toBe($ciphertext);

    $migration->up();
    expect($legacy->refresh()->getRawOriginal('webhook_secret'))->toBe($converted)
        ->and($unset->refresh()->getRawOriginal('webhook_secret'))->toBeNull();

    $migration->down();
    expect($legacy->refresh()->getRawOriginal('webhook_secret'))->toBe($secret)
        ->and($encrypted->refresh()->getRawOriginal('webhook_secret'))->toBe('existing-key')
        ->and($unset->refresh()->getRawOriginal('webhook_secret'))->toBeNull();

    $migration->down();
    expect($legacy->refresh()->getRawOriginal('webhook_secret'))->toBe($secret);
});
