<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\OpenApi\SpecMerger;

/*
 * STA-012 — SpecMerger overlays handwritten narrative fields (description,
 * summary, example, info, servers, parameters) onto the generated
 * structural skeleton. Structural keys (required, properties, paths) are
 * always taken from the generator; narrative keys survive across
 * regenerations untouched.
 */

it('preserves the top-level info block from the existing spec', function (): void {
    $merger = new SpecMerger;

    $existing = [
        'openapi' => '3.1.0',
        'info' => ['title' => 'Handwritten', 'version' => '0.3.0-dev'],
        'paths' => [],
    ];
    $generated = [
        'openapi' => '3.1.0',
        'paths' => ['/Things' => ['get' => ['operationId' => 'getThings', 'responses' => []]]],
        'components' => ['schemas' => []],
    ];

    $merged = $merger->merge($existing, $generated);

    expect($merged['info']['title'])->toBe('Handwritten');
});

it('overwrites structural fields with the generator output', function (): void {
    $merger = new SpecMerger;

    $existing = [
        'components' => [
            'schemas' => [
                'Thing' => [
                    'type' => 'object',
                    'required' => ['name'],
                    'properties' => ['name' => ['type' => 'string']],
                ],
            ],
        ],
    ];
    $generated = [
        'components' => [
            'schemas' => [
                'Thing' => [
                    'type' => 'object',
                    'required' => ['name', '@iot.id'],
                    'properties' => [
                        'name' => ['type' => 'string'],
                        '@iot.id' => ['type' => 'integer'],
                    ],
                ],
            ],
        ],
    ];

    $merged = $merger->merge($existing, $generated);

    expect($merged['components']['schemas']['Thing']['required'])
        ->toEqualCanonicalizing(['name', '@iot.id']);
    expect($merged['components']['schemas']['Thing']['properties'])
        ->toHaveKey('@iot.id');
});

it('preserves a per-property description on a generated schema', function (): void {
    $merger = new SpecMerger;

    $existing = [
        'components' => [
            'schemas' => [
                'Thing' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => [
                            'type' => 'string',
                            'description' => 'Handwritten name description.',
                        ],
                    ],
                ],
            ],
        ],
    ];
    $generated = [
        'components' => [
            'schemas' => [
                'Thing' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string', 'maxLength' => 255],
                    ],
                ],
            ],
        ],
    ];

    $merged = $merger->merge($existing, $generated);

    expect($merged['components']['schemas']['Thing']['properties']['name']['description'])
        ->toBe('Handwritten name description.');
    expect($merged['components']['schemas']['Thing']['properties']['name']['maxLength'])
        ->toBe(255);
});

it('preserves the handwritten components.parameters block', function (): void {
    $merger = new SpecMerger;

    $existing = [
        'components' => [
            'parameters' => [
                'FilterOption' => [
                    'in' => 'query',
                    'name' => '$filter',
                    'description' => 'OGC $filter option.',
                ],
            ],
        ],
    ];
    $generated = [
        'components' => ['schemas' => []],
    ];

    $merged = $merger->merge($existing, $generated);

    expect($merged['components']['parameters'])->toHaveKey('FilterOption');
});

it('preserves narrative schemas the generator does not emit', function (): void {
    $merger = new SpecMerger;

    $existing = [
        'components' => [
            'schemas' => [
                'GeoJsonGeometry' => [
                    'type' => 'object',
                    'description' => 'Handwritten GeoJSON helper schema.',
                ],
            ],
        ],
    ];
    $generated = ['components' => ['schemas' => []]];

    $merged = $merger->merge($existing, $generated);

    expect($merged['components']['schemas'])->toHaveKey('GeoJsonGeometry');
});

it('preserves a per-response description', function (): void {
    $merger = new SpecMerger;

    $existing = [
        'paths' => [
            '/Things' => [
                'get' => [
                    'responses' => [
                        '200' => ['description' => 'Collection of Things.'],
                    ],
                ],
            ],
        ],
    ];
    $generated = [
        'paths' => [
            '/Things' => [
                'get' => [
                    'operationId' => 'getThings',
                    'responses' => [
                        '200' => ['content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ThingCollection']]]],
                    ],
                ],
            ],
        ],
    ];

    $merged = $merger->merge($existing, $generated);

    expect($merged['paths']['/Things']['get']['responses']['200']['description'])
        ->toBe('Collection of Things.');
});
