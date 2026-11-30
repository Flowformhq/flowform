<?php

use Illuminate\Support\Facades\Route;
use Symfony\Component\Yaml\Yaml;

/** @return array<string, mixed> */
function openApiSpec(): array
{
    return Yaml::parseFile(public_path('docs/openapi.yaml'));
}

/** @return array<string, array<string, mixed>> */
function openApiOperations(): array
{
    $operations = [];
    foreach (openApiSpec()['paths'] as $path => $item) {
        foreach (array_intersect_key($item, array_flip(['get', 'post', 'put', 'patch', 'delete'])) as $method => $operation) {
            $operations[strtoupper($method).' '.$path] = $operation;
        }
    }

    return $operations;
}

/** @param array<string, mixed> $operation */
function openApiOperationHasExample(array $operation): bool
{
    foreach ($operation['responses'] ?? [] as $status => $response) {
        if ((string) $status === '204') {
            return true;
        }
        foreach ($response['content'] ?? [] as $content) {
            if (isset($content['example']) || isset($content['examples']) || isset($content['schema']['example'])) {
                return true;
            }
            foreach ($content['schema']['oneOf'] ?? [] as $schema) {
                if (isset($schema['example'])) {
                    return true;
                }
            }
        }
    }

    return false;
}

test('published OpenAPI spec is versioned 1.0.0', function () {
    expect(openApiSpec()['info']['version'])->toBe('1.0.0');
});

test('every registered api/v1 route is documented in the OpenAPI spec', function () {
    $documented = array_keys(openApiOperations());
    $missing = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $key = $method.' /'.$route->uri();
            if (! in_array($key, $documented, true)) {
                $missing[] = $key;
            }
        }
    }

    expect($missing)->toBe([], 'Run `php artisan scribe:generate` and document these routes: '.implode(', ', $missing));
});

test('every documented operation has a response example', function () {
    $withoutExample = array_keys(array_filter(
        openApiOperations(),
        fn (array $operation): bool => ! openApiOperationHasExample($operation),
    ));

    expect($withoutExample)->toBe([]);
});
