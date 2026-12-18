<?php

namespace App\Paperclip;

use App\Alert\SafeText;
use App\Entity\PaperclipSettings;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Runs after the checks of /monitor/run (RunCycle::afterChecks). Each incident (service DOWN) gets one Paperclip
 * issue, status todo, assigned to the responsible agent of the settings screen. The issue id is kept in the
 * incident (var/monitor/paperclip/incidents.json), so no second issue is opened while the service stays DOWN.
 * When the service is back, the issue gets a comment with the outage duration and the incident is closed.
 * A Paperclip failure is recorded on the incident and retried on the next run; the idempotency key of the
 * issue and the request id of the comment keep a retry from duplicating anything.
 */
final class IncidentReporter
{
    public const SECONDS_PER_CALL = 6;
    private const TIMEZONE = 'America/Sao_Paulo';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly PaperclipClient $paperclip,
        private readonly SecretBox $box,
        private readonly StateStore $states,
        private readonly JsonFileStore $files,
        #[Autowire(env: 'MONITOR_NAME')]
        private readonly string $monitorName = 'monitor',
    ) {
    }

    /**
     * @param list<array<string, mixed>> $transitions from StateStore::apply
     * @param array<string, array<string, mixed>> $clients client configs (ClientCatalog)
     * @return array{paperclip: array<string, int|bool>}
     */
    public function __invoke(array $transitions, array $clients, float $deadline): array
    {
        $incidents = $this->files->read('paperclip', 'incidents');
        if (!$transitions && !$incidents) {
            return ['paperclip' => ['open' => 0]];
        }
        $settings = $this->settings();
        if (null === $settings) {
            return ['paperclip' => ['configured' => false]]; // nothing is tracked until the connection is ready
        }

        $now = time();
        foreach ($transitions as $t) {
            $key = $t['client'] . '/' . $t['id'];
            if (StateStore::DOWN === $t['to'] && !isset($incidents[$key])) {
                $incidents[$key] = [
                    'client' => $t['client'],
                    'id' => $t['id'],
                    'opened_at' => (int) ($t['state']['since'] ?? $now),
                    'issue_id' => null,
                    'issue_identifier' => null,
                    'recovered_at' => null,
                    'attempts' => 0,
                    'last_error' => null,
                ];
            } elseif (StateStore::DOWN === $t['from'] && StateStore::DOWN !== $t['to'] && isset($incidents[$key])) {
                $incidents[$key]['recovered_at'] ??= $now;
            }
        }

        $count = ['created' => 0, 'commented' => 0, 'failed' => 0, 'open' => 0];
        $states = [];
        foreach ($incidents as $key => $incident) {
            $states[$incident['client']] ??= $this->states->forClient($incident['client']);
            $state = $states[$incident['client']][$incident['id']] ?? null;
            // Service gone from the sources or no longer DOWN without a transition seen here: the incident is over.
            if (null === $incident['recovered_at'] && StateStore::DOWN !== ($state['status'] ?? null)) {
                $incident['recovered_at'] = $now;
            }

            if (null !== $incident['recovered_at'] && null === $incident['issue_id']) {
                unset($incidents[$key]); // never reached Paperclip: nothing to close
                continue;
            }
            if (null === $incident['recovered_at'] && null !== $incident['issue_id']) {
                $incidents[$key] = $incident; // issue already open, service still DOWN: nothing to do
                continue;
            }
            if ($deadline - microtime(true) < self::SECONDS_PER_CALL) {
                $incidents[$key] = $incident;
                continue; // no time left in this run: next call
            }

            try {
                if (null === $incident['issue_id']) {
                    $issue = $this->paperclip->createIssue(
                        $settings['base_url'], $settings['key'], $settings['company_id'], $settings['agent_id'],
                        $this->title($incident, $state ?? [], $clients),
                        $this->description($incident, $state ?? [], $clients),
                        'c3po-incident-' . hash('sha256', $key . '@' . $incident['opened_at']),
                    );
                    $incident['issue_id'] = $issue['id'];
                    $incident['issue_identifier'] = $issue['identifier'];
                    $incident['last_error'] = null;
                    ++$count['created'];
                    $this->record($incident, null);
                } else {
                    $this->paperclip->comment(
                        $settings['base_url'], $settings['key'], $incident['issue_id'],
                        $this->recoveryComment($incident),
                        self::uuid('c3po-recovery:' . $key . '@' . $incident['opened_at']),
                    );
                    ++$count['commented'];
                    $this->record($incident, null);
                    unset($incidents[$key]);
                    continue;
                }
            } catch (PaperclipException $e) {
                ++$incident['attempts'];
                $incident['last_error'] = $e->getMessage();
                ++$count['failed'];
                if (1 === $incident['attempts']) {
                    $this->record($incident, $e->getMessage() . ' Nova tentativa na próxima rodada.');
                }
            }
            $incidents[$key] = $incident;
        }

        $count['open'] = count($incidents);
        $this->files->write('paperclip', 'incidents', $incidents);

        return ['paperclip' => $count];
    }

    /** Open incidents (for the admin): keyed by "client/id". */
    public function incidents(): array
    {
        return $this->files->read('paperclip', 'incidents');
    }

    /** @return array{base_url: string, key: string, company_id: string, agent_id: string}|null */
    private function settings(): ?array
    {
        try {
            $settings = $this->em->getRepository(PaperclipSettings::class)->findOneBy([]);
        } catch (\Throwable) {
            return null; // monitor database unavailable: the checks still run
        }
        if (null === $settings || !$settings->isReady() || !$this->box->isConfigured()) {
            return null;
        }

        return [
            'base_url' => $settings->getBaseUrl(),
            'key' => $this->box->reveal((string) $settings->getApiKeyEncrypted()),
            'company_id' => (string) $settings->getCompanyId(),
            'agent_id' => (string) $settings->getAgentId(),
        ];
    }

    /** Shown in the alert list of the service page, like the channel deliveries. */
    private function record(array $incident, ?string $error): void
    {
        $issue = $incident['issue_identifier'] ?? $incident['issue_id'];
        $this->states->recordAlert($incident['client'], $incident['id'], [
            'at' => time(),
            'event' => null === $incident['recovered_at'] ? 'down' : 'up',
            'to' => 'Paperclip' . (null !== $issue ? ' · issue ' . $issue : ''),
            'result' => null === $error ? 'sent' : 'failed',
            'error' => $error,
            'monitor' => $this->monitorName,
        ]);
    }

    /**
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $clients
     */
    private function title(array $incident, array $state, array $clients): string
    {
        $name = $state['target']['name'] ?? $incident['id'];
        $company = $clients[$incident['client']]['name'] ?? $incident['client'];

        return mb_substr(sprintf('[C3PO] Fora do ar: %s (%s)', $name, $company), 0, 200);
    }

    /**
     * @param array<string, mixed> $incident
     * @param array<string, mixed> $state
     * @param array<string, array<string, mixed>> $clients
     */
    public function description(array $incident, array $state, array $clients): string
    {
        $target = $state['target'] ?? [];
        $result = $state['last_result'] ?? [];
        $error = $result['error'] ?? null;
        if (isset($result['http_status'])) {
            $error = trim(($error ?? '') . ' (HTTP ' . $result['http_status'] . ')');
        }
        $minutes = max(1, (int) ceil(((int) ($target['min_interval'] ?? 60)) / 60));

        $lines = [
            'O C3PO detectou que este serviço está **fora do ar**. Investigue a causa e corrija.',
            '',
            '- **Serviço:** ' . ($target['name'] ?? $incident['id']),
            '- **URL:** ' . SafeText::url((string) ($target['url'] ?? '')),
            '- **Empresa no C3PO:** ' . ($clients[$incident['client']]['name'] ?? $incident['client']),
            '- **Erro:** ' . ($error ?: 'não informado'),
            '- **Fora do ar desde:** ' . self::when((int) $incident['opened_at']),
            '- **Tipo:** ' . ($target['type'] ?? null ?: 'não informado'),
            '- **Frequência de checagem:** a cada ' . $minutes . ' min',
        ];
        if (isset($result['response_ms'])) {
            $lines[] = '- **Tempo de resposta:** ' . $result['response_ms'] . ' ms';
        }
        $lines[] = '- **Incidente:** ' . $incident['client'] . '/' . $incident['id'];
        $lines[] = '';
        if (!empty($state['metrics'])) {
            $lines[] = 'Dados do /health (última leitura válida):';
            $lines[] = '';
            $lines[] = '```json';
            $lines[] = (string) json_encode($state['metrics'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $lines[] = '```';
        } else {
            $lines[] = 'Sem dados do /health para este serviço.';
        }
        $lines[] = '';
        $lines[] = 'Quando o serviço voltar, o C3PO comenta nesta issue com a duração da queda.';

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $incident */
    private function recoveryComment(array $incident): string
    {
        $from = (int) $incident['opened_at'];
        $to = (int) $incident['recovered_at'];

        return sprintf(
            'O C3PO confirmou que o serviço **normalizou** em %s. Ficou fora do ar por %s (desde %s).',
            self::when($to),
            self::duration(max(0, $to - $from)),
            self::when($from),
        );
    }

    public static function duration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds . ' s';
        }
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $parts = array_filter([$days ? $days . ' d' : null, $hours ? $hours . ' h' : null, $minutes ? $minutes . ' min' : null]);

        return implode(' ', $parts) ?: '0 min';
    }

    private static function when(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone(self::TIMEZONE))->format('d/m/Y H:i:s') . ' (Brasília)';
    }

    /** Deterministic RFC 4122 style UUID (v5 layout over SHA-1) from a name. */
    private static function uuid(string $name): string
    {
        $hash = sha1($name);

        return sprintf('%s-%s-5%s-%x%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 13, 3), (hexdec(substr($hash, 16, 2)) & 0x3F) | 0x80, substr($hash, 18, 2), substr($hash, 20, 12));
    }
}
