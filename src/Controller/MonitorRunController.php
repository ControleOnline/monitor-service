<?php

namespace App\Controller;

use App\OpenApi\ApiDoc;
use App\Monitor\RunCycle;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Entry point of the external web cron. Public on purpose (no secret in the cron): the run lock, the per-service
 * min_interval and MONITOR_RUN_MAX_SECONDS keep extra calls harmless. The response only carries counters.
 */
final class MonitorRunController
{
    #[Route('/monitor/run', name: 'monitor_run', methods: ['GET'])]
    #[ApiDoc(
        summary: 'Executa um ciclo do monitor',
        description: "Chamado pelo cron web externo. **Público, sem token** (o cron não guarda segredo): o lock do "
            . "ciclo, o `min_interval` de cada serviço e o `MONITOR_RUN_MAX_SECONDS` tornam chamadas extras "
            . "inofensivas.\n\nA resposta traz só contadores, sem identificar clientes ou serviços "
            . "(`transitions` é um número). Quando outro ciclo está em andamento, responde 200 com `skipped`.",
        responses: [
            200 => [
                'description' => 'Resumo do ciclo (ou ciclo pulado por lock).',
                'schema' => [
                    'type' => 'object',
                    'required' => ['monitor', 'version', 'startedAt', 'checked'],
                    'properties' => [
                        'monitor' => ['type' => 'string', 'description' => 'MONITOR_NAME desta instância.'],
                        'version' => ['type' => 'string'],
                        'startedAt' => ['type' => 'string', 'format' => 'date-time'],
                        'skipped' => ['type' => 'string', 'description' => 'Presente só quando outro ciclo está em andamento.'],
                        'durationMs' => ['type' => 'integer'],
                        'deadlineSeconds' => ['type' => 'integer'],
                        'clients' => ['type' => 'integer'],
                        'services' => ['type' => 'integer'],
                        'due' => ['type' => 'integer'],
                        'checked' => ['type' => 'integer'],
                        'failed' => ['type' => 'integer'],
                        'deferred' => ['type' => 'integer', 'description' => 'Serviços vencidos deixados para a próxima chamada.'],
                        'transitions' => ['type' => 'integer', 'description' => 'Quantidade de mudanças de estado (up/down).'],
                        'configErrors' => ['type' => 'object'],
                        'sourceErrors' => ['type' => 'object'],
                    ],
                ],
                'example' => [
                    'monitor' => 'c3po', 'version' => '0.10.1', 'startedAt' => '2026-12-09T12:00:00+00:00',
                    'durationMs' => 812, 'deadlineSeconds' => 20, 'clients' => 3, 'services' => 14, 'due' => 5,
                    'checked' => 5, 'failed' => 1, 'deferred' => 0, 'transitions' => 1,
                    'configErrors' => new \ArrayObject(), 'sourceErrors' => new \ArrayObject(),
                ],
            ],
            500 => ['description' => 'Erro inesperado no ciclo (ex.: disco do cache indisponível).'],
        ],
    )]
    public function __invoke(RunCycle $cycle): JsonResponse
    {
        $summary = $cycle->run();
        if (isset($summary['transitions']) && is_array($summary['transitions'])) {
            $summary['transitions'] = count($summary['transitions']);
        }

        $response = new JsonResponse($summary);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
