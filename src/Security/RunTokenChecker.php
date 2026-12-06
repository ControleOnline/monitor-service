<?php

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;

/**
 * Validates the token of GET /monitor/run: "Authorization: Bearer <token>" or "?token=<token>".
 * An empty configured token never matches (fail closed).
 */
final class RunTokenChecker
{
    public function __construct(
        #[Autowire(env: 'MONITOR_RUN_TOKEN')]
        private readonly string $token,
    ) {
    }

    public function isValid(Request $request): bool
    {
        if ('' === $this->token) {
            return false;
        }

        $given = '';
        $header = (string) $request->headers->get('Authorization', '');
        if (str_starts_with($header, 'Bearer ')) {
            $given = trim(substr($header, 7));
        } elseif ($request->query->has('token')) {
            $given = (string) $request->query->get('token');
        }

        return '' !== $given && hash_equals($this->token, $given);
    }
}
