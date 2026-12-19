<?php

namespace App\Monitor;

/**
 * Built-in webhook receipt checks (monitor-service#65, api-platform-integration#390).
 *
 * The iFood healthcheck failures of 15/12 and 18/12/2026 were only noticed when
 * iFood e-mailed about them. The C3PO now checks the receipt health endpoints
 * of the iFood and 99Food webhooks itself: each endpoint reports when the last
 * authenticated webhook was received, and the check fails when the absence
 * passes the configured threshold. A failure follows the normal incident flow
 * (deduplicated Paperclip issue for the SysAdmin, escalation, recovery report).
 *
 * Configuration (env): MONITOR_WEBHOOK_ENABLED (default on),
 * MONITOR_WEBHOOK_CLIENT (default controle-online),
 * MONITOR_WEBHOOK_IFOOD_URL / MONITOR_WEBHOOK_99FOOD_URL,
 * MONITOR_WEBHOOK_IFOOD_MAX_AGE_SECONDS (default 900),
 * MONITOR_WEBHOOK_99FOOD_MAX_AGE_SECONDS (default 86400; 99Food has no
 * keepalive, so absence only alerts after a full day without any event).
 */
final class WebhookTargets
{
    /** @param array<string, string> $env */
    public static function fromEnv(array $env): array
    {
        if (in_array(strtolower(trim($env['MONITOR_WEBHOOK_ENABLED'] ?? '1')), ['0', 'false', 'no', 'off'], true)) {
            return [];
        }

        $client = trim($env['MONITOR_WEBHOOK_CLIENT'] ?? '') ?: 'controle-online';

        return [
            new Target(
                $client,
                'webhook-ifood',
                'Webhook iFood (recebimento)',
                trim($env['MONITOR_WEBHOOK_IFOOD_URL'] ?? '') ?: 'https://api.controleonline.com/webhook/health/ifood',
                'webhook',
                timeout: 10,
                expectedStatus: [200],
                minInterval: 60,
                type: 'webhook',
                webhookMaxAgeSeconds: self::positiveInt($env['MONITOR_WEBHOOK_IFOOD_MAX_AGE_SECONDS'] ?? null, 900),
            ),
            new Target(
                $client,
                'webhook-99food',
                'Webhook 99Food (recebimento)',
                trim($env['MONITOR_WEBHOOK_99FOOD_URL'] ?? '') ?: 'https://api.controleonline.com/webhook/health/99food',
                'webhook',
                timeout: 10,
                expectedStatus: [200],
                minInterval: 60,
                type: 'webhook',
                webhookMaxAgeSeconds: self::positiveInt($env['MONITOR_WEBHOOK_99FOOD_MAX_AGE_SECONDS'] ?? null, 86400),
            ),
        ];
    }

    private static function positiveInt(?string $value, int $default): int
    {
        return null !== $value && is_numeric($value) && (int) $value > 0 ? (int) $value : $default;
    }
}
