<?php

declare(strict_types=1);

namespace App\Support\Scribe;

use Knuckles\Camel\Extraction\ExtractedEndpointData;
use Knuckles\Scribe\Extracting\Strategies\Strategy;

/**
 * One controller method can back both a guest and a token route, so auth is read from the route, not the docblock.
 */
class AuthenticatedFromRouteMiddleware extends Strategy
{
    /**
     * @param  array<string, mixed>  $settings
     * @return array{authenticated: bool}
     */
    public function __invoke(ExtractedEndpointData $endpointData, array $settings = []): array
    {
        return ['authenticated' => in_array('auth:sanctum', $endpointData->route->gatherMiddleware(), true)];
    }
}
