<?php

declare(strict_types=1);

use App\Filament\Pages\ApiTokensPage;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Models\AuditLog;
use App\Models\Field;
use App\Models\FieldType;
use App\Models\Form;
use App\Models\Step;
use App\Models\User;
use App\Models\WebhookSubscription;
use App\Support\TokenAbility;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;

/**
 * @return list<string>
 */
function auditActions(): array
{
    return AuditLog::orderBy('id')->pluck('action')->all();
}

test('form configuration changes are recorded with the acting user and changed keys only', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $form = Form::create(['user_id' => $admin->id, 'name' => 'Contact', 'slug' => 'audit-contact', 'type' => 'endpoint', 'is_active' => true]);

    $this->actingAs($admin);
    $form->update(['name' => 'Contact us', 'webhook_secret' => 'super-secret-value']);

    $log = AuditLog::where('action', 'form.updated')->sole();

    expect($log->user_id)->toBe($admin->id)
        ->and($log->auditable_type)->toBe(Form::class)
        ->and($log->auditable_id)->toBe($form->id)
        ->and($log->details['changed'])->toEqualCanonicalizing(['name', 'webhook_secret'])
        ->and(json_encode($log->details))->not->toContain('super-secret-value');
});

test('form steps and fields record create and delete events', function () {
    $form = Form::create(['name' => 'Wizard', 'slug' => 'audit-wizard', 'is_active' => true]);
    $step = Step::create(['form_id' => $form->id, 'step_number' => 1, 'title' => 'One']);
    $field = Field::create([
        'form_id' => $form->id,
        'step_id' => $step->id,
        'field_type_id' => FieldType::create(['name' => 'text', 'component' => 'text-input'])->id,
        'code' => 'email',
        'label' => 'Email',
    ]);
    $field->delete();

    expect(auditActions())->toBe(['form.created', 'step.created', 'field.created', 'field.deleted']);
});

test('webhook secret rotation is recorded without the secret value', function () {
    $user = User::factory()->create();
    $subscription = WebhookSubscription::create(['user_id' => $user->id, 'target_url' => 'https://hooks.example.com/a', 'secret' => 'old-secret', 'events' => ['submission.created']]);

    $subscription->update(['secret' => 'rotated-secret']);

    $log = AuditLog::where('action', 'webhook_subscription.updated')->sole();

    $logged = AuditLog::pluck('details')->toJson();

    expect($log->details['changed'])->toBe(['secret'])
        ->and($logged)->not->toContain('old-secret')
        ->and($logged)->not->toContain('rotated-secret');
});

test('delivery bookkeeping on a webhook subscription is not audited', function () {
    $subscription = WebhookSubscription::create(['user_id' => User::factory()->create()->id, 'target_url' => 'https://hooks.example.com/b', 'events' => ['submission.created']]);

    $subscription->forceFill(['failure_count' => 3])->save();

    expect(auditActions())->toBe(['webhook_subscription.created']);
});

test('role and plan changes are recorded with before and after values', function () {
    $user = User::factory()->create(['plan' => 'free', 'is_admin' => false]);

    $user->update(['is_admin' => true]);
    $user->update(['plan' => 'pro']);

    $role = AuditLog::where('action', 'user.role_changed')->sole();
    $plan = AuditLog::where('action', 'user.plan_changed')->sole();

    expect($role->auditable_id)->toBe($user->id)
        ->and(array_keys($role->details))->toBe(['is_admin'])
        ->and($role->details['is_admin']['from'])->toBeFalse()
        ->and($role->details['is_admin']['to'])->toBeTrue()
        ->and(array_keys($plan->details))->toBe(['plan'])
        ->and($plan->details['plan']['from'])->toBe('free')
        ->and($plan->details['plan']['to'])->toBe('pro');
});

test('routine user updates are not audited', function () {
    $user = User::factory()->create();

    $user->update(['name' => 'Renamed', 'credits_balance' => 10]);

    expect(AuditLog::count())->toBe(0);
});

test('only admins can view the audit log', function () {
    $this->actingAs(User::factory()->create())->get(AuditLogResource::getUrl())->assertForbidden();
    $this->actingAs(User::factory()->create(['is_admin' => true]))->get(AuditLogResource::getUrl())->assertOk();
});

test('the audit log lists entries and is read-only', function () {
    $admin = User::factory()->create(['is_admin' => true]);
    $this->actingAs($admin);
    $form = Form::create(['user_id' => $admin->id, 'name' => 'Listed', 'slug' => 'audit-listed', 'type' => 'endpoint', 'is_active' => true]);

    Livewire::test(ListAuditLogs::class)
        ->assertCanSeeTableRecords(AuditLog::where('auditable_id', $form->id)->get())
        ->assertTableActionDoesNotExist('edit')
        ->assertTableActionDoesNotExist('delete');

    expect(AuditLogResource::canCreate())->toBeFalse()
        ->and(array_keys(AuditLogResource::getPages()))->toBe(['index']);
});

test('API token issuance and revocation are recorded, but token use is not', function () {
    $user = User::factory()->create();
    $this->actingAs($user);

    Livewire::test(ApiTokensPage::class)->callAction('create_token', data: [
        'name' => 'Audited Integration',
        'abilities' => [TokenAbility::FormsRead->value],
    ]);

    $token = PersonalAccessToken::where('name', 'Audited Integration')->sole();
    $token->forceFill(['last_used_at' => now()])->save();

    Livewire::test(ApiTokensPage::class)->callTableAction('revoke', $token);

    expect(auditActions())->toBe(['personal_access_token.created', 'personal_access_token.deleted'])
        ->and(AuditLog::where('auditable_id', $token->id)->pluck('user_id')->unique()->all())->toBe([$user->id]);
});
