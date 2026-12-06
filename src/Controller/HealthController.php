<?php

namespace App\Controller;

use App\Version;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Healthcheck in the standard contract (status, version, timestamp). Never touches the database.
 */
final class HealthController
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    public function __invoke(Version $version): JsonResponse
    {
        $response = new JsonResponse([
            'status' => 'ok',
            'version' => $version->get(),
            'timestamp' => date(DATE_ATOM),
        ]);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
