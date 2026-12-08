<?php

namespace App\Controller;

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
