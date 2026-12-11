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

test('form schema describes branching rule items and nullable destinations', function () {
    $operation = openApiOperations()['GET /api/v1/forms/{uuid}/schema'];
    $data = $operation['responses'][200]['content']['application/json']['schema']['properties']['data'];
    $branching = $data['properties']['steps']['items']['properties']['branching'];
    $fields = $branching['items']['properties'];

    expect($branching['type'])->toBe('array')
        ->and($branching['items']['type'])->toBe('object')
        ->and(array_map(fn (array $field): string => $field['type'], $fields))->toBe([
            'depends_on_field_code' => 'string',
            'operator' => 'string',
            'value' => 'string',
            'action' => 'string',
            'target_step_number' => 'integer',
            'order' => 'integer',
        ]);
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

test('every documented request body has an example', function () {
    $withoutExample = [];

    foreach (openApiOperations() as $key => $operation) {
        foreach ($operation['requestBody']['content'] ?? [] as $content) {
            $properties = $content['schema']['properties'] ?? [];
            $hasExample = isset($content['example']) || isset($content['schema']['example'])
                || array_filter($properties, fn (array $property): bool => array_key_exists('example', $property)) !== [];
            if (! $hasExample) {
                $withoutExample[] = $key;
            }
        }
    }

    expect($withoutExample)->toBe([]);
});

test('documented authentication matches each api/v1 route middleware', function () {
    $operations = openApiOperations();
    $mismatched = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/')) {
            continue;
        }
        $requiresToken = in_array('auth:sanctum', $route->gatherMiddleware(), true);
        foreach (array_diff($route->methods(), ['HEAD']) as $method) {
            $key = $method.' /'.$route->uri();
            $documentedPublic = ($operations[$key]['security'] ?? null) === [];
            if ($requiresToken === $documentedPublic) {
                $mismatched[] = $key;
            }
        }
    }

    expect($mismatched)->toBe([]);
});

test('every operationId in the OpenAPI spec is unique', function () {
    $ids = array_column(openApiOperations(), 'operationId');
    $duplicates = array_keys(array_filter(array_count_values($ids), fn (int $n) => $n > 1));

    expect($ids)->toHaveCount(count(openApiOperations()))
        ->and($duplicates)->toBe([]);
});
