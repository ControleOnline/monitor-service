<?php

namespace App\Controller;

use App\OpenApi\ApiDoc;
use App\OpenApi\SpecBuilder;
use App\Entity\Company;
use App\Monitor\RegistrationStore;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Self-registration endpoint of the healthcheck SDK (contract: healthcheck-sdk schema/registration.schema.json).
 * Authenticated by the company registration token (generated in the admin); only its sha256 hash is stored,
 * in companies.registration_token_hash. The lookup goes to the database (read-only connection) on every call,
 * so a token regenerated in the admin is valid (and the old one invalid) immediately.
 */
final class MonitorRegisterController
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.readonly_connection')]
        private readonly Connection $readonly,
        private readonly RegistrationStore $registrations,
    ) {
    }

    #[Route('/monitor/register', name: 'monitor_register', methods: ['POST'])]
    #[ApiDoc(
        summary: 'Auto-registro de um agente de healthcheck',
        description: "Usado pelos agentes (healthcheck-sdk, healthcheck-wordpress) para se registrarem no monitor. "
            . "Autenticado pelo **token de registro da empresa** (`Authorization: Bearer <token>`), gerado no painel. "
            . "O campo `client` precisa ser o slug da empresa dona do token.\n\n"
            . "Registrar de novo a mesma URL atualiza o registro e responde 200; o primeiro registro responde 201.",
        security: [SpecBuilder::COMPANY_TOKEN],
        requestBody: [
            'schema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['url', 'name', 'client'],
                'properties' => [
                    'url' => ['type' => 'string', 'format' => 'uri', 'maxLength' => 2048, 'description' => 'URL http(s) do healthcheck do serviço.'],
                    'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                    'client' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9-]{0,59}$', 'description' => 'Slug da empresa dona do token.'],
                    'version' => ['type' => 'string', 'maxLength' => 64],
                    'environment' => ['type' => 'string', 'maxLength' => 40],
                    'sdk' => [
                        'type' => 'object',
                        'required' => ['name', 'version'],
                        'properties' => ['name' => ['type' => 'string'], 'version' => ['type' => 'string']],
                    ],
                ],
            ],
            'example' => [
                'url' => 'https://api.acme.com.br/health', 'name' => 'API Acme', 'client' => 'acme',
                'version' => '2.3.1', 'environment' => 'production',
                'sdk' => ['name' => 'healthcheck-sdk', 'version' => '1.2.0'],
            ],
        ],
        responses: [
            200 => ['description' => 'Registro já existente, atualizado.', 'example' => ['status' => 'registered', 'id' => 'a1b2c3d4e5f6']],
            201 => ['description' => 'Serviço registrado.', 'example' => ['status' => 'registered', 'id' => 'a1b2c3d4e5f6']],
            401 => [
                'description' => 'Sem token, token inválido/regenerado ou empresa inativa.',
                'headers' => ['WWW-Authenticate' => ['schema' => ['type' => 'string', 'example' => 'Bearer']]],
                'schema' => ['$ref' => '#/components/schemas/Error'],
                'example' => ['error' => 'unauthorized'],
            ],
            403 => [
                'description' => 'O token é de outra empresa (`client` diferente do slug do token).',
                'schema' => ['$ref' => '#/components/schemas/Error'],
                'example' => ['error' => 'token does not belong to this client'],
            ],
            422 => [
                'description' => 'Payload inválido (`details` lista os problemas) ou limite de serviços registrados atingido.',
                'schema' => ['$ref' => '#/components/schemas/Error'],
                'example' => ['error' => 'invalid payload', 'details' => ['url must be an http(s) URL', 'name is required (max 120)']],
            ],
        ],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $header = (string) $request->headers->get('Authorization', '');
        $token = str_starts_with($header, 'Bearer ') ? trim(substr($header, 7)) : '';
        $client = '' === $token ? null : $this->clientForToken($token);
        if (null === $client) {
            return new JsonResponse(['error' => 'unauthorized'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $payload = json_decode($request->getContent(), true);
        $errors = is_array($payload) ? $this->validate($payload) : ['payload must be a JSON object'];
        if ($errors) {
            return new JsonResponse(['error' => 'invalid payload', 'details' => $errors], 422);
        }
        if ($payload['client'] !== $client) {
            return new JsonResponse(['error' => 'token does not belong to this client'], 403);
        }

        try {
            $result = $this->registrations->register($client, $payload);
        } catch (\OverflowException) {
            return new JsonResponse(['error' => 'too many registered services'], 422);
        }

        return new JsonResponse(['status' => 'registered', 'id' => $result['id']], $result['created'] ? 201 : 200);
    }

    private function clientForToken(string $token): ?string
    {
        $slug = $this->readonly->fetchOne(
            'SELECT slug FROM monitor_companies WHERE registration_token_hash = :hash AND active = :active',
            ['hash' => Company::hashToken($token), 'active' => true],
            ['active' => ParameterType::BOOLEAN],
        );

        return is_string($slug) ? $slug : null;
    }

    /** @return list<string> */
    private function validate(array $p): array
    {
        $errors = [];
        $allowed = ['url', 'name', 'client', 'version', 'environment', 'sdk'];
        if ($unknown = array_diff(array_keys($p), $allowed)) {
            $errors[] = 'unknown fields: ' . implode(', ', $unknown);
        }
        $url = $p['url'] ?? null;
        if (!is_string($url) || strlen($url) > 2048 || false === filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            $errors[] = 'url must be an http(s) URL';
        }
        if (!is_string($p['name'] ?? null) || '' === trim($p['name']) || mb_strlen($p['name']) > 120) {
            $errors[] = 'name is required (max 120)';
        }
        if (!is_string($p['client'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $p['client'])) {
            $errors[] = 'client is required';
        }
        foreach (['version' => 64, 'environment' => 40] as $field => $max) {
            if (isset($p[$field]) && (!is_string($p[$field]) || mb_strlen($p[$field]) > $max)) {
                $errors[] = $field . ' must be a string (max ' . $max . ')';
            }
        }
        if (isset($p['sdk']) && (!is_array($p['sdk']) || !is_string($p['sdk']['name'] ?? null) || !is_string($p['sdk']['version'] ?? null))) {
            $errors[] = 'sdk must have name and version';
        }

        return $errors;
    }
}
