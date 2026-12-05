<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Models\SocialAccount;
use App\Models\User;
use App\Support\SocialProviders;
use Filament\Notifications\Notification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

class SocialLoginController
{
    public function redirect(string $provider): \Symfony\Component\HttpFoundation\RedirectResponse
    {
        $this->validateProvider($provider);

        return Socialite::driver($provider)->redirect();
    }

    public function callback(string $provider): RedirectResponse
    {
        $this->validateProvider($provider);

        $socialiteUser = Socialite::driver($provider)->user();

        $user = $this->findOrCreateUser($provider, $socialiteUser);

        if (! $user) {
            Notification::make()
                ->danger()
                ->title('Sign-in failed')
                ->body('We could not sign you in with '.ucfirst($provider).'. Make sure your email is verified with the provider. If you already have a FlowForm account with this email, sign in with your password.')
                ->send();

            return redirect()->route('filament.admin.auth.login');
        }

        Auth::login($user, true);

        return redirect()->intended(config('filament.panels.admin.path', '/admin'));
    }

    protected function findOrCreateUser(string $provider, SocialiteUser $socialiteUser): ?User
    {
        $socialAccount = SocialAccount::where('provider', $provider)
            ->where('provider_id', $socialiteUser->getId())
            ->first();

        if ($socialAccount) {
            $socialAccount->update([
                'token' => $socialiteUser->token,
                'refresh_token' => $socialiteUser->refreshToken,
                'token_expires_at' => $socialiteUser->expiresIn
                    ? now()->addSeconds($socialiteUser->expiresIn)
                    : null,
            ]);

            return $socialAccount->user;
        }

        $email = $this->verifiedEmail($provider, $socialiteUser);

        if ($email === null) {
            return null;
        }

        $user = User::where('email', $email)->first();

        if ($user && $user->email_verified_at === null) {
            return null;
        }

        if (! $user) {
            $user = (new User)->forceFill([
                'name' => $socialiteUser->getName() ?? $socialiteUser->getNickname() ?? 'User',
                'email' => $email,
                'password' => Hash::make(Str::random(32)),
                'email_verified_at' => now(),
            ]);
            $user->save();
        }

        $user->socialAccounts()->create([
            'provider' => $provider,
            'provider_id' => $socialiteUser->getId(),
            'token' => $socialiteUser->token,
            'refresh_token' => $socialiteUser->refreshToken,
            'token_expires_at' => $socialiteUser->expiresIn
                ? now()->addSeconds($socialiteUser->expiresIn)
                : null,
        ]);

        return $user;
    }

    protected function verifiedEmail(string $provider, SocialiteUser $socialiteUser): ?string
    {
        $email = $socialiteUser->getEmail();

        if (blank($email)) {
            return null;
        }

        return match ($provider) {
            // Socialite's GitHub driver replaces the profile email with the primary verified address from /user/emails, or null.
            'github' => $email,
            'google' => in_array($socialiteUser->getRaw()['email_verified'] ?? null, [true, 'true'], true) ? $email : null,
            default => null,
        };
    }

    protected function validateProvider(string $provider): void
    {
        if (! SocialProviders::isEnabled($provider)) {
            abort(404);
        }
    }
}
