<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Telemetry\TelemetryContract;
use App\Services\Telemetry\TelemetryService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(TelemetryService::class, function ($app) {
            return new TelemetryService(
                $app->make(HttpFactory::class),
                config('flowform.telemetry.endpoint'),
                config('flowform.telemetry.enabled'),
            );
        });

        $this->app->bind(TelemetryContract::class, TelemetryService::class);
    }

    public function boot(): void
    {
        $proxies = (string) config('flowform.trusted_proxies');
        // "*" trusts only the immediate peer (Symfony's REMOTE_ADDR), not every IP: Laravel's own "*"
        // means 0.0.0.0/0, which takes the leftmost, client-controlled X-Forwarded-For entry.
        $trusted = $proxies === '*'
            ? ['REMOTE_ADDR']
            : array_values(array_filter(array_map('trim', explode(',', $proxies))));
        TrustProxies::at($trusted);
        // An empty at() falls back to this config; when that is null Laravel trusts every proxy for
        // *.on-forge.com / *.on-vapor.com hosts, and the Host header is client-controlled.
        config(['trustedproxy.proxies' => $trusted]);

        if (app()->environment('production') || request()->header('X-Forwarded-Proto') === 'https') {
            URL::forceScheme('https');
        }

        RateLimiter::for('api-public', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));

        RateLimiter::for('api-auth', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));

        RateLimiter::for('endpoint-submissions', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));
    }
}
