<?php

namespace App\Controller;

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
