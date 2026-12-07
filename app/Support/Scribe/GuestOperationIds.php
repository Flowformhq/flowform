<?php

declare(strict_types=1);

namespace App\Support\Scribe;

use Knuckles\Camel\Output\OutputEndpointData;
use Knuckles\Scribe\Writing\OpenApiSpecGenerators\OpenApiGenerator;

// Guest routes share controller methods (and so Scribe's derived operationIds) with their
// authenticated twins; SDK generators and agent tool catalogs need operationIds to be unique.
class GuestOperationIds extends OpenApiGenerator
{
    /**
     * @param  array<string, mixed>  $pathItem
     * @param  array<int, array{description: string, name: string, endpoints: OutputEndpointData[]}>  $groupedEndpoints
     * @return array<string, mixed>
     */
    public function pathItem(array $pathItem, array $groupedEndpoints, OutputEndpointData $endpoint): array
    {
        if (str_starts_with($endpoint->uri, 'api/v1/public/') && isset($pathItem['operationId'])) {
            $pathItem['operationId'] = 'guest'.ucfirst((string) $pathItem['operationId']);
        }

        return $pathItem;
    }
}
