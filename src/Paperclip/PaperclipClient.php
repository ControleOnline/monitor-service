<?php

namespace App\Paperclip;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Minimal client of the Paperclip REST API (<base>/api/...), authenticated with "Authorization: Bearer <key>".
 * The recommended key is a board API key (acts as the board user: lists companies and agents, creates and
 * assigns issues, comments). An agent API key also works for its own company.
 */
class PaperclipClient
{
    public const TIMEOUT = 5;

    private readonly Client $http;

    public function __construct(
        #[Autowire(service: 'monitor.http_handler')]
        ?callable $handler = null,
    ) {
        // A bare handler skips Guzzle's middleware (http_errors, json): wrap it in a stack.
        $this->http = new Client(['handler' => \GuzzleHttp\HandlerStack::create($handler), 'http_errors' => true]);
    }

    /**
     * Companies the credential can see, as id => name. A board key lists every accessible company; an agent
     * key only sees its own company (through /agents/me).
     *
     * @return array<string, string>
     */
    public function companies(string $baseUrl, string $key): array
    {
        try {
            $rows = $this->get($baseUrl, $key, '/api/companies?scope=accessible');
        } catch (PaperclipException $e) {
            if (!in_array($e->status, [401, 403], true)) {
                throw $e;
            }
            $me = $this->get($baseUrl, $key, '/api/agents/me');
            $companyId = (string) ($me['companyId'] ?? '');
            if ('' === $companyId) {
                throw $e;
            }
            try {
                $rows = [$this->get($baseUrl, $key, '/api/companies/' . rawurlencode($companyId))];
            } catch (PaperclipException) {
                $rows = [['id' => $companyId, 'name' => 'Empresa do agente']];
            }
        }

        $out = [];
        foreach ($rows as $row) {
            if (isset($row['id'])) {
                $out[(string) $row['id']] = (string) ($row['name'] ?? $row['id']);
            }
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Active agents of a company, as id => label ("Name · title").
     *
     * @return array<string, string>
     */
    public function agents(string $baseUrl, string $key, string $companyId): array
    {
        $out = [];
        foreach ($this->get($baseUrl, $key, '/api/companies/' . rawurlencode($companyId) . '/agents') as $agent) {
            if (!isset($agent['id']) || in_array($agent['status'] ?? null, ['terminated', 'archived'], true)) {
                continue;
            }
            $name = (string) ($agent['name'] ?? $agent['id']);
            $title = trim((string) ($agent['title'] ?? ''));
            $out[(string) $agent['id']] = '' !== $title && $title !== $name ? $name . ' · ' . $title : $name;
        }
        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Creates an issue. The idempotency key makes a retry after a lost response return the same issue.
     *
     * @return array{id: string, identifier: ?string}
     */
    public function createIssue(string $baseUrl, string $key, string $companyId, string $agentId, string $title, string $description, string $idempotencyKey): array
    {
        $issue = $this->send('POST', $baseUrl, $key, '/api/companies/' . rawurlencode($companyId) . '/issues', [
            'title' => $title,
            'description' => $description,
            'status' => 'todo',
            'priority' => 'high',
            'assigneeAgentId' => $agentId,
            'idempotencyKey' => $idempotencyKey,
        ]);
        if (!isset($issue['id'])) {
            throw new PaperclipException('Resposta do Paperclip sem id da issue.');
        }

        return ['id' => (string) $issue['id'], 'identifier' => isset($issue['identifier']) ? (string) $issue['identifier'] : null];
    }

    /** Closes an issue after recovery (best effort: the recovery comment is the report). */
    public function closeIssue(string $baseUrl, string $key, string $issueId): void
    {
        $this->send('PATCH', $baseUrl, $key, '/api/issues/' . rawurlencode($issueId), [
            'status' => 'done',
        ]);
    }

    /** Adds a comment; the client request id (UUID) keeps a retried comment from being posted twice. */
    public function comment(string $baseUrl, string $key, string $issueId, string $body, string $clientRequestId): void
    {
        $this->send('POST', $baseUrl, $key, '/api/issues/' . rawurlencode($issueId) . '/comments', [
            'body' => $body,
            'clientRequestId' => $clientRequestId,
        ]);
    }

    /** @return array<mixed> */
    private function get(string $baseUrl, string $key, string $path): array
    {
        return $this->send('GET', $baseUrl, $key, $path);
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array<mixed>
     */
    private function send(string $method, string $baseUrl, string $key, string $path, ?array $json = null): array
    {
        $options = [
            'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json', 'User-Agent' => 'controleonline-monitor'],
            'timeout' => self::TIMEOUT,
            'connect_timeout' => 3,
        ];
        if (null !== $json) {
            $options['json'] = $json;
        }
        try {
            $response = $this->http->request($method, rtrim($baseUrl, '/') . $path, $options);
        } catch (RequestException $e) {
            $status = $e->getResponse()?->getStatusCode();
            if (null === $status) {
                throw new PaperclipException('Sem conexão com o Paperclip.', null, $e);
            }

            throw new PaperclipException(match ($status) {
                401 => 'Credencial recusada pelo Paperclip (HTTP 401).',
                403 => 'Credencial sem permissão para esta operação (HTTP 403).',
                404 => 'Endereço ou recurso não encontrado no Paperclip (HTTP 404).',
                default => 'Paperclip respondeu HTTP ' . $status . '.',
            }, $status, $e);
        } catch (ConnectException $e) {
            throw new PaperclipException('Sem conexão com o Paperclip.', null, $e);
        } catch (\Throwable $e) {
            throw new PaperclipException('Falha ao falar com o Paperclip.', null, $e);
        }

        $data = json_decode((string) $response->getBody(), true);
        if (!is_array($data)) {
            throw new PaperclipException('Resposta do Paperclip não é JSON.');
        }

        return $data;
    }
}
