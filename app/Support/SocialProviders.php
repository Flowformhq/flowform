<?php

declare(strict_types=1);

namespace App\Support;

final class SocialProviders
{
    public const SUPPORTED = ['github', 'google'];

    /**
     * @return list<string>
     */
    public static function enabled(): array
    {
        /** @var array<int, string> $listed */
        $listed = (array) config('flowform.auth.providers', []);

        return array_values(array_filter(
            self::SUPPORTED,
            fn (string $provider): bool => in_array($provider, $listed, true)
                && filled(config("services.{$provider}.client_id"))
                && filled(config("services.{$provider}.client_secret")),
        ));
    }

    public static function isEnabled(string $provider): bool
    {
        return in_array($provider, self::enabled(), true);
    }
}
