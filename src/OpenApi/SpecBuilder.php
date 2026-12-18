<?php

namespace App\OpenApi;

use App\Version;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Builds the OpenAPI 3.1 document from the router: every route whose controller method carries #[ApiDoc]
 * becomes an operation. Routes without ApiDoc (admin panel, logout, the docs themselves) are left out.
 */
final class SpecBuilder
{
    public const COMPANY_TOKEN = 'companyToken';

    private const TAGS = [
        ['name' => 'Saúde', 'description' => 'Healthcheck do próprio monitor.'],
        ['name' => 'Monitor', 'description' => 'Ciclo de checagem e auto-registro dos agentes de healthcheck.'],
        ['name' => 'Navegador', 'description' => 'Páginas HTML públicas (login e instalação). Não são API JSON.'],
    ];

    public function __construct(
        private readonly RouterInterface $router,
        private readonly Version $version,
    ) {
    }

    /** @return array<string, mixed> */
    public function build(string $serverUrl = ''): array
    {
        $paths = [];
        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $doc = $this->docFor($route);
            if (null === $doc) {
                continue;
            }
            foreach ($route->getMethods() ?: ['GET'] as $method) {
                $paths[$route->getPath()][strtolower($method)] = $this->operation($name, $method, $doc);
            }
        }
        ksort($paths);

        $spec = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Controle Online Monitor',
                'version' => $this->version->get(),
                'description' => "API pública do monitor de serviços da Controle Online.\n\n"
                    . "O painel administrativo fica em [/admin](/admin) (login obrigatório). "
                    . 'Esta documentação é gerada a partir do código (`/docs.json`).',
            ],
            'tags' => self::TAGS,
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    self::COMPANY_TOKEN => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'Token de registro da empresa, gerado no painel (/admin → Empresas). '
                            . 'Só o hash sha256 é guardado; regenerar invalida o anterior na hora.',
                    ],
                ],
                'schemas' => [
                    'Error' => [
                        'type' => 'object',
                        'required' => ['error'],
                        'properties' => [
                            'error' => ['type' => 'string'],
                            'details' => ['type' => 'array', 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
        ];
        if ('' !== $serverUrl) {
            $spec['servers'] = [['url' => $serverUrl]];
        }

        return $spec;
    }

    /** ApiDoc of the route's controller method, or null when it is not documented. */
    public function docFor(Route $route): ?ApiDoc
    {
        $method = $this->controllerMethod($route);
        if (null === $method) {
            return null;
        }
        $attributes = $method->getAttributes(ApiDoc::class);

        return $attributes ? $attributes[0]->newInstance() : null;
    }

    private function controllerMethod(Route $route): ?\ReflectionMethod
    {
        $controller = $route->getDefault('_controller');
        if (!is_string($controller)) {
            return null;
        }
        [$class, $method] = str_contains($controller, '::') ? explode('::', $controller, 2) : [$controller, '__invoke'];
        if (!class_exists($class) || !method_exists($class, $method)) {
            return null;
        }

        return new \ReflectionMethod($class, $method);
    }

    /** @return array<string, mixed> */
    private function operation(string $routeName, string $method, ApiDoc $doc): array
    {
        $operation = [
            'operationId' => $routeName . '_' . strtolower($method),
            'tags' => [$doc->tag],
            'summary' => $doc->summary,
        ];
        if ('' !== $doc->description) {
            $operation['description'] = $doc->description;
        }
        $operation['security'] = array_map(static fn (string $scheme) => [$scheme => []], $doc->security);
        if (null !== $doc->requestBody && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $operation['requestBody'] = [
                'required' => $doc->requestBody['required'] ?? true,
                'content' => [$doc->requestBody['contentType'] ?? 'application/json' => $this->media($doc->requestBody)],
            ];
        }
        foreach ($doc->responses as $status => $response) {
            $entry = ['description' => $response['description']];
            if (isset($response['headers'])) {
                $entry['headers'] = $response['headers'];
            }
            if (isset($response['schema']) || array_key_exists('example', $response)) {
                $entry['content'] = [$response['contentType'] ?? 'application/json' => $this->media($response)];
            }
            $operation['responses'][(string) $status] = $entry;
        }

        return $operation;
    }

    /**
     * @param array<string, mixed> $source
     *
     * @return array<string, mixed>|\ArrayObject<string, mixed> ArrayObject keeps an empty media object as {} in JSON
     */
    private function media(array $source): array|\ArrayObject
    {
        $media = [];
        if (isset($source['schema'])) {
            $media['schema'] = $source['schema'];
        }
        if (array_key_exists('example', $source)) {
            $media['example'] = $source['example'];
        }

        return $media ?: new \ArrayObject();
    }
}
