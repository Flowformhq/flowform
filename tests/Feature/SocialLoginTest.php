<?php

declare(strict_types=1);

use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

beforeEach(function () {
    config([
        'flowform.auth.providers' => ['github', 'google'],
        'services.github.client_id' => 'gh-id',
        'services.github.client_secret' => 'gh-secret',
        'services.google.client_id' => 'google-id',
        'services.google.client_secret' => 'google-secret',
    ]);
});

/**
 * @param  array<string, mixed>  $raw
 */
function fakeSocialiteUser(string $provider, string $id, ?string $email, array $raw = []): void
{
    $user = (new SocialiteUser)->setRaw($raw)->map([
        'id' => $id,
        'name' => 'Ada Lovelace',
        'nickname' => 'ada',
        'email' => $email,
    ])->setToken('provider-token');

    Socialite::shouldReceive('driver')->with($provider)->andReturn(
        Mockery::mock(Provider::class, ['user' => $user])
    );
}

dataset('providers', [
    'github' => ['github', []],
    'google' => ['google', ['email_verified' => true]],
]);

test('a new social user gets an account and is logged in', function (string $provider, array $raw) {
    fakeSocialiteUser($provider, 'ext-1', 'ada@example.com', $raw);

    $this->get("/auth/{$provider}/callback")->assertRedirect('/admin');

    $user = User::where('email', 'ada@example.com')->sole();
    $this->assertAuthenticatedAs($user);
    expect($user->email_verified_at)->not->toBeNull()
        ->and($user->socialAccounts()->where('provider', $provider)->value('provider_id'))->toBe('ext-1');
})->with('providers');

test('a returning social user logs into the linked account', function (string $provider, array $raw) {
    $user = User::factory()->create(['email' => 'old@example.com']);
    $user->socialAccounts()->create(['provider' => $provider, 'provider_id' => 'ext-2']);
    fakeSocialiteUser($provider, 'ext-2', 'new@example.com', $raw);

    $this->get("/auth/{$provider}/callback")->assertRedirect('/admin');

    $this->assertAuthenticatedAs($user);
    expect(User::count())->toBe(1);
})->with('providers');

test('a verified provider email links to the existing user', function (string $provider, array $raw) {
    $user = User::factory()->create(['email' => 'ada@example.com']);
    fakeSocialiteUser($provider, 'ext-3', 'ada@example.com', $raw);

    $this->get("/auth/{$provider}/callback")->assertRedirect('/admin');

    $this->assertAuthenticatedAs($user);
    expect(SocialAccount::where('user_id', $user->id)->where('provider', $provider)->exists())->toBeTrue();
})->with('providers');

test('an unverified Google email is not linked to an existing user', function () {
    $user = User::factory()->create(['email' => 'victim@example.com']);
    fakeSocialiteUser('google', 'attacker', 'victim@example.com', ['email_verified' => false]);

    $this->get('/auth/google/callback')->assertRedirect(route('filament.admin.auth.login'));

    $this->assertGuest();
    expect($user->socialAccounts()->count())->toBe(0)
        ->and(SocialAccount::count())->toBe(0);
});

test('a verified provider email is not linked to an existing account whose email is unverified', function (string $provider, array $raw) {
    $user = User::factory()->unverified()->create(['email' => 'ada@example.com']);
    fakeSocialiteUser($provider, 'ext-6', 'ada@example.com', $raw);

    $this->get("/auth/{$provider}/callback")->assertRedirect(route('filament.admin.auth.login'));

    $this->assertGuest();
    expect($user->socialAccounts()->count())->toBe(0);
})->with('providers');

test('changing a user email clears its verification so it cannot be used to capture a social login', function () {
    $user = User::factory()->create(['email' => 'attacker@example.com']);
    $user->update(['email' => 'victim@example.com']);

    expect($user->fresh()->email_verified_at)->toBeNull();

    fakeSocialiteUser('google', 'victim-google', 'victim@example.com', ['email_verified' => true]);
    $this->get('/auth/google/callback')->assertRedirect(route('filament.admin.auth.login'));

    $this->assertGuest();
    expect(SocialAccount::count())->toBe(0);
});

test('an unverified Google email does not create an account', function () {
    fakeSocialiteUser('google', 'ext-4', 'someone@example.com', []);

    $this->get('/auth/google/callback')->assertRedirect(route('filament.admin.auth.login'));

    $this->assertGuest();
    expect(User::count())->toBe(0);
});

test('a GitHub account without a verified primary email is refused', function () {
    fakeSocialiteUser('github', 'ext-5', null);

    $this->get('/auth/github/callback')->assertRedirect(route('filament.admin.auth.login'));

    $this->assertGuest();
    expect(User::count())->toBe(0);
});

test('providers that are not listed return 404', function () {
    config(['flowform.auth.providers' => ['github']]);

    $this->get('/auth/google/redirect')->assertNotFound();
    $this->get('/auth/google/callback')->assertNotFound();
});

test('providers without credentials return 404', function () {
    config(['services.github.client_secret' => null]);

    $this->get('/auth/github/redirect')->assertNotFound();
});

test('unknown providers return 404', function () {
    config(['flowform.auth.providers' => ['github', 'google', 'facebook'], 'services.facebook.client_id' => 'x', 'services.facebook.client_secret' => 'y']);

    $this->get('/auth/facebook/redirect')->assertNotFound();
});

test('the login page shows buttons only for enabled providers', function () {
    config(['services.google.client_id' => null]);

    $this->get('/admin/login')->assertOk()
        ->assertSee('Continue with GitHub')
        ->assertDontSee('Continue with Google');
});

test('no social buttons render without provider credentials', function () {
    config(['services.github.client_id' => null, 'services.google.client_id' => null]);

    $this->get('/admin/login')->assertOk()
        ->assertDontSee('Continue with GitHub')
        ->assertDontSee('Continue with Google')
        ->assertDontSee('class="social-auth-container"', false);
});

test('provider OAuth tokens are not stored', function (string $provider, array $raw) {
    fakeSocialiteUser($provider, 'ext-9', 'ada@example.com', $raw);

    $this->get("/auth/{$provider}/callback")->assertRedirect('/admin');

    $account = SocialAccount::where('provider_id', 'ext-9')->sole();
    expect($account->getRawOriginal('token'))->toBeNull()
        ->and($account->getRawOriginal('refresh_token'))->toBeNull();
})->with('providers');

test('the cleanup migration clears previously stored tokens', function () {
    $user = User::factory()->create();
    DB::table('social_accounts')->insert([
        'user_id' => $user->id, 'provider' => 'github', 'provider_id' => 'old',
        'token' => 'plain-access', 'refresh_token' => 'plain-refresh', 'token_expires_at' => now(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    (require database_path('migrations/2026_12_05_000000_clear_social_account_tokens.php'))->up();

    $row = (array) DB::table('social_accounts')->where('provider_id', 'old')->first();

    expect($row['token'])->toBeNull()
        ->and($row['refresh_token'])->toBeNull()
        ->and($row['token_expires_at'])->toBeNull();
});

test('a mixed-case local email is linked, not duplicated', function (string $provider, array $raw) {
    $user = User::factory()->create(['email' => 'Ada@Example.com', 'email_verified_at' => now()]);
    fakeSocialiteUser($provider, 'ext-case', 'ada@EXAMPLE.com', $raw);

    $this->get("/auth/{$provider}/callback")->assertRedirect('/admin');

    $this->assertAuthenticatedAs($user);
    expect(User::count())->toBe(1);
})->with('providers');

test('new social users are stored with a lowercased email', function () {
    fakeSocialiteUser('github', 'ext-lower', 'New.Person@Example.COM');

    $this->get('/auth/github/callback')->assertRedirect('/admin');

    expect(User::sole()->email)->toBe('new.person@example.com');
});

test('when emails differ only in case, the exact lowercase account is linked', function () {
    User::factory()->unverified()->create(['email' => 'ADA@example.com']);
    $exact = User::factory()->create(['email' => 'ada@example.com']);
    fakeSocialiteUser('github', 'ext-dup', 'Ada@Example.com');

    $this->get('/auth/github/callback')->assertRedirect('/admin');

    $this->assertAuthenticatedAs($exact);
    expect(SocialAccount::sole()->user_id)->toBe($exact->id);
})->skip(fn () => DB::getDriverName() === 'mysql', 'MySQL\'s unique email index is case-insensitive.');

test('ambiguous case-insensitive matches without an exact match are refused', function () {
    User::factory()->create(['email' => 'Ada@Example.com']);
    User::factory()->create(['email' => 'ADA@example.com']);
    fakeSocialiteUser('github', 'ext-amb', 'ada@example.com');

    $this->get('/auth/github/callback')->assertRedirect(route('filament.admin.auth.login'));

    $this->assertGuest();
    expect(User::count())->toBe(2)
        ->and(SocialAccount::count())->toBe(0);
})->skip(fn () => DB::getDriverName() === 'mysql', 'MySQL\'s unique email index is case-insensitive.');

test('social login does not link a verified email that only matches under the database collation', function () {
    $user = User::factory()->create(['email' => 'résumé@example.com']);
    fakeSocialiteUser('github', 'ext-accent', 'resume@example.com');

    $this->get('/auth/github/callback')->assertRedirect();

    expect(auth()->id())->not->toBe($user->id)
        ->and($user->socialAccounts()->exists())->toBeFalse();
});
