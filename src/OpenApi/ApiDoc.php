<?php

namespace App\OpenApi;

/**
 * OpenAPI description of a public route, declared next to the controller so the published spec (/docs.json)
 * cannot drift from the code: path, HTTP methods and operationId come from the real route, the rest from here.
 * OpenApiTest fails when a public route has no ApiDoc.
 *
 * $responses: status code => ['description' => string, 'contentType' => ?string (default application/json),
 *                             'schema' => ?array, 'example' => mixed, 'headers' => ?array]
 * $requestBody: ['contentType' => ?string, 'schema' => array, 'example' => mixed, 'required' => ?bool]
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final class ApiDoc
{
    /**
     * @param list<string>                     $security  names of the securitySchemes required (empty = public)
     * @param array<string, mixed>|null        $requestBody
     * @param array<int, array<string, mixed>> $responses
     */
    public function __construct(
        public readonly string $summary,
        public readonly string $description = '',
        public readonly string $tag = 'Monitor',
        public readonly array $security = [],
        public readonly ?array $requestBody = null,
        public readonly array $responses = [],
    ) {
    }
}
