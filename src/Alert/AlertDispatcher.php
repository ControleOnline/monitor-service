<?php

namespace App\Alert;

use App\Alert\Channel\ChannelSender;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Version;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Runs after the checks of /monitor/run (RunCycle::afterChecks). Each UP->DOWN transition (and DOWN->UP when
 * alerts.notify_recovery is on) becomes an incident in a disk queue; the queue is delivered to every enabled
 * channel and, on DOWN, to every enabled AI webhook, while the time budget of the run allows. What does not
 * fit waits for the next call; nothing is sent twice. Each delivery goes through the rate limiter and the
 * circuit breaker and is recorded in the service history.
 */
final class AlertDispatcher
{
    public const SECONDS_PER_DELIVERY = 6;
    public const MAX_TIMEOUT = 5;
    public const EXPIRE_SECONDS = 3600;
    private const HISTORY_IN_PAYLOAD = 10;

    /** @var array<string, ChannelSender> */
    private array $senders = [];

    /** @param iterable<ChannelSender> $senders */
    public function __construct(
        #[AutowireIterator('monitor.channel_sender')]
        iterable $senders,
        private readonly AiWebhookNotifier $ai,
        private readonly AlertRateLimiter $limiter,
        private readonly CircuitBreaker $circuits,
        private readonly StateStore $states,
        private readonly JsonFileStore $files,
        private readonly Version $version,
        #[Autowire(env: 'MONITOR_NAME')]
        private readonly string $monitorName,
    ) {
        foreach ($senders as $sender) {
            $this->senders[$sender::type()] = $sender;
        }
    }

    /**
     * @param list<array<string, mixed>> $transitions from StateStore::apply
     * @param array<string, array<string, mixed>> $clients client configs (ClientCatalog)
     * @return array{alerts: array<string, int>}
     */
    public function __invoke(array $transitions, array $clients, float $deadline): array
    {
        $now = time();
        $this->enqueue($transitions, $clients, $now);

        $count = ['sent' => 0, 'failed' => 0, 'suppressed' => 0, 'expired' => 0, 'queued' => 0];
        $queue = $this->files->read('alerts', 'queue');
        $remaining = [];
        foreach ($queue as $incident) {
            $config = $clients[$incident['client']] ?? null;
            if (null === $config || $now - $incident['at'] > self::EXPIRE_SECONDS) {
                ++$count['expired'];
                continue;
            }
            foreach ($this->deliveries($incident, $config) as $key => $delivery) {
                if (in_array($key, $incident['done'], true)) {
                    continue;
                }
                $left = $deadline - microtime(true);
                if ($left < self::SECONDS_PER_DELIVERY) {
                    break;
                }
                $outcome = $this->deliver($incident, $config, $key, $delivery, min(self::MAX_TIMEOUT, $left - 1));
                ++$count[$outcome];
                $incident['done'][] = $key;
            }
            if (count($incident['done']) < count($this->deliveries($incident, $config))) {
                $remaining[] = $incident;
            }
        }
        $count['queued'] = count($remaining);
        $this->files->write('alerts', 'queue', $remaining);

        return ['alerts' => $count];
    }

    /** @param array<string, array<string, mixed>> $clients */
    private function enqueue(array $transitions, array $clients, int $now): void
    {
        $new = [];
        foreach ($transitions as $t) {
            $event = StateStore::DOWN === $t['to'] ? 'down' : (StateStore::UP === $t['to'] && StateStore::DOWN === $t['from'] ? 'up' : null);
            $config = $clients[$t['client']] ?? null;
            if (null === $event || null === $config || ('up' === $event && !$config['alerts']['notify_recovery'])) {
                continue;
            }
            $new[] = ['client' => $t['client'], 'id' => $t['id'], 'event' => $event, 'at' => $now, 'state' => $this->snapshot($t['state']), 'done' => []];
        }
        if ($new) {
            $this->files->update('alerts', 'queue', static fn (array $queue) => [...$queue, ...$new]);
        }
    }

    /**
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $config
     * @return array<string, array{kind: string, item: array<string, mixed>}> keyed by "channel:<id>" / "ai:<id>"
     */
    private function deliveries(array $incident, array $config): array
    {
        $list = [];
        foreach ($config['channels'] as $channel) {
            if ($channel['enabled'] && isset($this->senders[$channel['type']])) {
                $list['channel:' . $channel['id']] = ['kind' => 'channel', 'item' => $channel];
            }
        }
        if ('down' === $incident['event']) {
            foreach ($config['ais'] as $ai) {
                if ($ai['enabled']) {
                    $list['ai:' . $ai['id']] = ['kind' => 'ai', 'item' => $ai];
                }
            }
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $config
     * @param array{kind: string, item: array<string, mixed>} $delivery
     * @return 'sent'|'failed'|'suppressed'
     */
    private function deliver(array $incident, array $config, string $key, array $delivery, float $timeout): string
    {
        $circuit = $incident['client'] . '|' . $key;
        $record = ['at' => time(), 'event' => $incident['event'], 'to' => $key, 'monitor' => $this->monitorName];

        if ($this->circuits->isOpen($circuit)) {
            $result = ['result' => 'circuit_open'];
        } elseif (!$this->limiter->allow($incident['client'], $incident['id'], $key, $incident['event'], $config['alerts']['min_seconds_between_alerts'])) {
            $result = ['result' => 'rate_limited'];
        } else {
            try {
                if ('ai' === $delivery['kind']) {
                    $this->ai->notify($delivery['item'], $this->payload($incident, $config), $timeout);
                } else {
                    [$subject, $text] = $this->message($incident, $config);
                    $this->senders[$delivery['item']['type']]->send($delivery['item'], $subject, $text, $timeout);
                }
                $this->circuits->success($circuit);
                $result = ['result' => 'sent'];
            } catch (\Throwable $e) {
                $this->circuits->failure($circuit);
                $result = ['result' => 'failed', 'error' => SafeText::error($e)];
            }
        }
        $this->states->recordAlert($incident['client'], $incident['id'], $record + $result);

        return match ($result['result']) {
            'sent' => 'sent',
            'failed' => 'failed',
            default => 'suppressed',
        };
    }

    /**
     * Same text on every monitor except the "[monitor]" prefix: whoever receives alerts from c3po and r2d2
     * sees they are the same incident (incident key = client/service), without the monitors talking to each other.
     *
     * @return array{0: string, 1: string}
     */
    private function message(array $incident, array $config): array
    {
        $s = $incident['state'];
        $down = 'down' === $incident['event'];
        $subject = sprintf('[%s] %s: %s', $this->monitorName, $down ? 'FORA DO AR' : 'NORMALIZADO', $s['target']['name'] ?? $incident['id']);
        $lines = [
            'Cliente: ' . ('' !== $config['name'] ? $config['name'] : $incident['client']),
            'Serviço: ' . ($s['target']['name'] ?? $incident['id']) . ' (' . $incident['id'] . ')',
            'URL: ' . SafeText::url($s['target']['url'] ?? ''),
        ];
        $last = $s['last_result'] ?? [];
        if (isset($last['http_status'])) {
            $lines[] = 'HTTP: ' . $last['http_status'];
        }
        if (isset($last['error'])) {
            $lines[] = 'Erro: ' . $last['error'];
        }
        if (isset($last['http_status'], $last['response_ms'])) {
            $lines[] = 'Tempo: ' . $last['response_ms'] . ' ms';
        }
        $lines[] = 'Desde: ' . date('d/m/Y H:i:s', (int) ($s['since'] ?? $incident['at']));
        $lines[] = 'Incidente: ' . $incident['client'] . '/' . $incident['id'] . ' · monitor ' . $this->monitorName;

        return [$subject, implode("\n", $lines)];
    }

    /** @return array<string, mixed> AI webhook payload (no credentials) */
    private function payload(array $incident, array $config): array
    {
        $s = $incident['state'];

        return [
            'event' => 'service.' . $incident['event'],
            'incident' => $incident['client'] . '/' . $incident['id'],
            'monitor' => ['name' => $this->monitorName, 'version' => $this->version->get()],
            'detected_at' => date(DATE_ATOM, $incident['at']),
            'client' => ['id' => $incident['client'], 'name' => $config['name']],
            'service' => [
                'id' => $incident['id'],
                'name' => $s['target']['name'] ?? $incident['id'],
                'url' => SafeText::url($s['target']['url'] ?? ''),
                'method' => $s['target']['method'] ?? 'GET',
                'source' => $s['target']['source'] ?? null,
            ],
            'status' => $s['status'] ?? null,
            'since' => isset($s['since']) ? date(DATE_ATOM, (int) $s['since']) : null,
            'consecutive_failures' => $s['failures'] ?? null,
            'last_result' => $s['last_result'] ?? null,
            'history' => array_map(
                static fn (array $h) => ['at' => date(DATE_ATOM, (int) $h['at'])] + array_diff_key($h, ['at' => true]),
                array_slice($s['history'] ?? [], 0, self::HISTORY_IN_PAYLOAD),
            ),
            'metrics' => $s['metrics'] ?? null,
        ];
    }

    /** Keeps only what the messages need, so the queue file stays small. */
    private function snapshot(array $state): array
    {
        $snapshot = array_intersect_key($state, array_flip(['target', 'status', 'since', 'failures', 'last_result', 'metrics']));
        $snapshot['history'] = array_slice($state['history'] ?? [], 0, self::HISTORY_IN_PAYLOAD);

        return $snapshot;
    }
}
