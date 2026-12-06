<?php

namespace App\Controller;

use App\Monitor\RunCycle;
use App\Security\RunTokenChecker;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Entry point of the external web cron. Requires the run token.
 */
final class MonitorRunController
{
    #[Route('/monitor/run', name: 'monitor_run', methods: ['GET'])]
    public function __invoke(Request $request, RunTokenChecker $tokens, RunCycle $cycle): JsonResponse
    {
        if (!$tokens->isValid($request)) {
            return new JsonResponse(['error' => 'unauthorized'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $response = new JsonResponse($cycle->run());
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
