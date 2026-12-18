<?php

namespace App\Controller;

use App\OpenApi\ApiDoc;
use App\Version;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Healthcheck in the standard contract (status, version, timestamp). Never touches the database.
 */
final class HealthController
{
    #[Route('/health', name: 'health', methods: ['GET'])]
    #[ApiDoc(
        summary: 'Healthcheck do monitor',
        description: 'Contrato padrão de healthcheck da Controle Online. Público, sem autenticação. Não consulta '
            . 'o banco: responde 200 mesmo com o MySQL fora. Resposta com `Cache-Control: no-store`.',
        tag: 'Saúde',
        responses: [
            200 => [
                'description' => 'Monitor no ar.',
                'schema' => [
                    'type' => 'object',
                    'required' => ['status', 'version', 'timestamp'],
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => ['ok']],
                        'version' => ['type' => 'string', 'description' => 'Conteúdo do arquivo VERSION.'],
                        'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                    ],
                ],
                'example' => ['status' => 'ok', 'version' => '0.10.1', 'timestamp' => '2026-12-09T12:00:00+00:00'],
            ],
        ],
    )]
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
