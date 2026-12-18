<?php

namespace App\Alert;

use App\Security\SecretBox;
use GuzzleHttp\Client;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Calls an AI webhook with the incident context. The body is signed with HMAC-SHA256 over "<timestamp>.<body>"
 * using the AI's secret, sent in X-Monitor-Signature ("sha256=<hex>") with X-Monitor-Timestamp.
 * No server credentials are ever part of the payload: the AI has its own.
 */
final class AiWebhookNotifier
{
    private readonly Client $http;

    public function __construct(
        private readonly SecretBox $box,
        #[Autowire(env: 'MONITOR_NAME')]
        private readonly string $monitorName,
        #[Autowire(service: 'monitor.http_handler')]
        ?callable $handler = null,
    ) {
        $this->http = new Client(array_filter(['handler' => $handler, 'http_errors' => true]));
    }

    /**
     * @param array<string, mixed> $ai      AI config from ClientCatalog (secret still encrypted)
     * @param array<string, mixed> $payload incident context (see AlertDispatcher::payload)
     */
    public function notify(array $ai, array $payload, float $timeout): void
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $timestamp = (string) time();

        $this->http->post($ai['webhook_url'], [
            'body' => $body,
            'headers' => [
                'Content-Type' => 'application/json',
                'User-Agent' => 'controleonline-monitor/' . $this->monitorName,
                'X-Monitor-Name' => $this->monitorName,
                'X-Monitor-Timestamp' => $timestamp,
                'X-Monitor-Signature' => 'sha256=' . self::sign($timestamp, $body, $this->box->reveal($ai['secret'])),
            ],
            'timeout' => $timeout,
            'connect_timeout' => min(3, $timeout),
        ]);
    }

    public static function sign(string $timestamp, string $body, string $secret): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }
}
