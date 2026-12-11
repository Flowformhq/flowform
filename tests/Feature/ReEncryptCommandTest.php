<?php

declare(strict_types=1);

use App\Models\AuditLog;
use App\Models\Form;
use App\Models\MailSetting;
use App\Models\NotificationChannel;
use App\Models\Submission;
use App\Models\User;
use App\Models\WebhookSubscription;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

function newAppKey(): string
{
    return 'base64:'.base64_encode(Encrypter::generateKey('aes-256-cbc'));
}

/**
 * @param  list<string>  $previous
 */
function useAppKeys(string $current, array $previous = []): void
{
    config(['app.key' => $current, 'app.previous_keys' => $previous]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');
}

/**
 * @return array{form: Form, submission: Submission, mail: MailSetting, channel: NotificationChannel, webhook: WebhookSubscription}
 */
function seedEncryptedRecords(): array
{
    $user = User::factory()->create();
    $form = Form::create(['user_id' => $user->id, 'name' => 'Secure', 'slug' => 'secure', 'type' => 'endpoint', 'is_active' => true, 'is_encrypted' => true, 'captcha_secret' => 'captcha-secret', 'webhook_secret' => 'form-webhook-secret']);

    return [
        'form' => $form,
        'submission' => Submission::create(['form_id' => $form->id, 'status' => 'completed', 'is_encrypted' => true, 'data' => ['email' => 'pii@example.com']]),
        'mail' => MailSetting::create(['driver' => 'smtp', 'host' => 'smtp.example.com', 'port' => 587, 'password' => 'mail-password', 'api_key' => 'mail-api-key', 'is_active' => true]),
        'channel' => $form->notificationChannels()->create(['type' => NotificationChannel::TYPE_SLACK, 'config' => ['webhook_url' => 'https://hooks.slack.com/services/T/B/X'], 'is_active' => true]),
        'webhook' => WebhookSubscription::create(['user_id' => $user->id, 'target_url' => 'https://hooks.example.com/a', 'secret' => 'webhook-secret', 'events' => ['submission.created']]),
    ];
}

test('re-encrypts every encrypted column under the new key', function () {
    $old = newAppKey();
    $new = newAppKey();
    useAppKeys($old);
    $records = seedEncryptedRecords();

    useAppKeys($new, [$old]);
    $this->artisan('flowform:re-encrypt')->expectsOutputToContain('Re-encrypted 7 values')->assertSuccessful();

    useAppKeys($new);
    expect($records['form']->fresh()->captcha_secret)->toBe('captcha-secret')
        ->and($records['form']->fresh()->webhook_secret)->toBe('form-webhook-secret')
        ->and($records['submission']->fresh()->data)->toBe(['email' => 'pii@example.com'])
        ->and($records['mail']->fresh()->password)->toBe('mail-password')
        ->and($records['mail']->fresh()->api_key)->toBe('mail-api-key')
        ->and($records['channel']->fresh()->config)->toBe(['webhook_url' => 'https://hooks.slack.com/services/T/B/X'])
        ->and($records['webhook']->fresh()->secret)->toBe('webhook-secret')
        ->and(AuditLog::where('action', 'encryption.re_encrypted')->sole()->details)->toBe(['re_encrypted' => 7, 'undecryptable' => 0]);
});

test('is idempotent: values already on the current key are left alone', function () {
    $old = newAppKey();
    $new = newAppKey();
    useAppKeys($old);
    seedEncryptedRecords();
    useAppKeys($new, [$old]);

    $this->artisan('flowform:re-encrypt')->assertSuccessful();
    $after = DB::table('webhook_subscriptions')->value('secret');

    $this->artisan('flowform:re-encrypt')->expectsOutputToContain('Re-encrypted 0 values')->assertSuccessful();
    expect(DB::table('webhook_subscriptions')->value('secret'))->toBe($after);
});

test('dry run reports without writing', function () {
    $old = newAppKey();
    useAppKeys($old);
    seedEncryptedRecords();
    $before = DB::table('submissions')->value('data');

    useAppKeys(newAppKey(), [$old]);
    $this->artisan('flowform:re-encrypt --dry-run')->expectsOutputToContain('7 values would be re-encrypted')->assertSuccessful();

    expect(DB::table('submissions')->value('data'))->toBe($before)
        ->and(AuditLog::where('action', 'encryption.re_encrypted')->exists())->toBeFalse();
});

test('fails and leaves the value untouched when no configured key can decrypt it', function () {
    $lost = newAppKey();
    useAppKeys($lost);
    $records = seedEncryptedRecords();
    $before = DB::table('webhook_subscriptions')->value('secret');

    useAppKeys(newAppKey());
    $this->artisan('flowform:re-encrypt')
        ->expectsOutputToContain('webhook_subscriptions.secret #'.$records['webhook']->id)
        ->assertFailed();

    expect(DB::table('webhook_subscriptions')->value('secret'))->toBe($before);
});

test('plaintext submissions are not touched', function () {
    useAppKeys(newAppKey());
    $form = Form::create(['name' => 'Plain', 'slug' => 'plain', 'type' => 'endpoint', 'is_active' => true]);
    Submission::create(['form_id' => $form->id, 'status' => 'completed', 'data' => ['email' => 'plain@example.com']]);

    $this->artisan('flowform:re-encrypt')->expectsOutputToContain('Re-encrypted 0 values')->assertSuccessful();
});
