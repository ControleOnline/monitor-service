<?php

namespace App\Monitor;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\TransferStats;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs HTTP checks concurrently with Guzzle (curl multi under the hood, no curl_* calls here).
 */
class Checker
{
    public const CONCURRENCY = 10;

    private readonly Client $http;

    public function __construct(
        private readonly ContractValidator $contract,
        #[Autowire(service: 'monitor.http_handler')]
        ?callable $handler = null,
        #[Autowire(env: 'MONITOR_NAME')]
        string $monitorName = 'monitor',
    ) {
        $this->http = new Client(array_filter([
            'handler' => $handler,
            'http_errors' => false,
            'allow_redirects' => ['max' => 5],
            'headers' => ['User-Agent' => 'ControleOnline-Monitor/' . $monitorName],
        ]));
    }

    /**
     * @param list<Target> $targets
     * @return array<string, CheckResult> keyed by Target::key()
     */
    public function check(array $targets): array
    {
        $results = [];
        $started = [];
        $requests = function () use ($targets, &$started) {
            foreach ($targets as $i => $target) {
                yield $i => function () use ($target, $i, &$started) {
                    $started[$i] = microtime(true);

                    return $this->http->sendAsync(new Request($target->method, $target->url, ['Accept' => $target->contract ? 'application/json' : '*/*']), [
                        'timeout' => $target->timeout,
                        'connect_timeout' => min(5, $target->timeout),
                    ]);
                };
            }
        };

        $elapsed = static fn (int $i) => (int) round((microtime(true) - ($started[$i] ?? microtime(true))) * 1000);
        (new Pool($this->http, $requests(), [
            'concurrency' => self::CONCURRENCY,
            'fulfilled' => function (ResponseInterface $response, int $i) use ($targets, &$results, $elapsed) {
                $results[$targets[$i]->key()] = $this->evaluate($targets[$i], $response, $elapsed($i));
            },
            'rejected' => function (\Throwable $reason, int $i) use ($targets, &$results, $elapsed) {
                $results[$targets[$i]->key()] = new CheckResult(false, null, $elapsed($i), self::describe($reason));
            },
        ]))->promise()->wait();

        return $results;
    }

    private function evaluate(Target $target, ResponseInterface $response, int $ms): CheckResult
    {
        $status = $response->getStatusCode();
        $ok = in_array($status, $target->expectedStatus, true);
        $error = $ok ? null : 'unexpected HTTP ' . $status;

        if (null !== $target->webhookMaxAgeSeconds) {
            return $this->evaluateWebhook($target, $response, $ms, $status);
        }

        if (!$target->contract || 'HEAD' === $target->method) {
            return new CheckResult($ok, $status, $ms, $error);
        }

        $report = $this->contract->validate((string) $response->getBody());
        if (!$report['valid']) {
            return new CheckResult(false, $status, $ms, $error ?? 'invalid healthcheck contract', false);
        }
        if ('down' === $report['status']) {
            // The service answers but reports itself down (HTTP 503 in the contract).
            return new CheckResult(false, $status, $ms, 'service reports down', true, 'down', $report['metrics']);
        }
        if (503 === $status) {
            $ok = false;
        }

        return new CheckResult($ok, $status, $ms, $ok ? null : $error, true, $report['status'], $report['metrics']);
    }

    /**
     * Webhook receipt check: the health endpoint reports the last authenticated
     * webhook received. Absence beyond the threshold is DOWN even when the
     * endpoint itself answers (HTTP 503 from the endpoint also counts).
     */
    private function evaluateWebhook(Target $target, ResponseInterface $response, int $ms, int $status): CheckResult
    {
        $data = json_decode((string) $response->getBody(), true);
        $age = is_array($data) && is_numeric($data['age_seconds'] ?? null) ? (int) $data['age_seconds'] : null;
        $metrics = is_array($data) ? array_filter([
            'integration' => $data['integration'] ?? null,
            'event_type' => $data['event_type'] ?? null,
            'last_received_at' => $data['last_received_at'] ?? null,
            'age_seconds' => $age,
            'max_age_seconds' => $target->webhookMaxAgeSeconds,
        ], static fn ($v) => null !== $v) : null;

        if (200 !== $status) {
            $error = null === $age
                ? 'nenhum webhook recebido ainda (HTTP ' . $status . ')'
                : sprintf('webhook sem recebimento há %ds (limiar %ds, HTTP %d)', $age, $target->webhookMaxAgeSeconds, $status);

            return new CheckResult(false, $status, $ms, $error, true, 'down', $metrics);
        }
        if (null === $age) {
            return new CheckResult(false, $status, $ms, 'health do webhook sem age_seconds', false, null, $metrics);
        }
        if ($age > $target->webhookMaxAgeSeconds) {
            return new CheckResult(false, $status, $ms, sprintf('webhook sem recebimento há %ds (limiar %ds)', $age, $target->webhookMaxAgeSeconds), true, 'down', $metrics);
        }

        return new CheckResult(true, $status, $ms, null, true, 'ok', $metrics);
    }

    public static function describe(\Throwable $e): string
    {
        return match (true) {
            $e instanceof ConnectException && str_contains(strtolower($e->getMessage()), 'timed out') => 'timeout',
            $e instanceof ConnectException => 'connection failed',
            $e instanceof RequestException && str_contains(strtolower($e->getMessage()), 'timed out') => 'timeout',
            $e instanceof RequestException => 'request failed',
            default => 'check failed',
        };
    }
}
