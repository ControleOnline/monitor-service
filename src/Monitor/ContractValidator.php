<?php

namespace App\Monitor;

/**
 * Lightweight validation of the healthcheck contract (healthcheck-sdk schema/health.schema.json, v1):
 * required status/version/timestamp and well-typed optional metric blocks.
 */
final class ContractValidator
{
    private const STATUSES = ['ok', 'degraded', 'down'];
    private const METRIC_BLOCKS = ['memory', 'cpu', 'disk'];

    /** @return array{valid: bool, status: ?string, metrics: ?array<string, mixed>} */
    public function validate(string $body): array
    {
        $data = json_decode($body, true);
        if (!is_array($data)
            || !in_array($data['status'] ?? null, self::STATUSES, true)
            || !is_string($data['version'] ?? null) || '' === $data['version']
            || !is_string($data['timestamp'] ?? null) || false === strtotime($data['timestamp'])) {
            return ['valid' => false, 'status' => null, 'metrics' => null];
        }

        $metrics = [];
        foreach (self::METRIC_BLOCKS as $block) {
            if (!isset($data[$block])) {
                continue;
            }
            if (!is_array($data[$block])) {
                return ['valid' => false, 'status' => $data['status'], 'metrics' => null];
            }
            foreach ($data[$block] as $key => $value) {
                if (is_string($key) && (is_int($value) || is_float($value))) {
                    $metrics[$block][$key] = $value;
                }
            }
        }
        if (isset($data['checks']) && is_array($data['checks'])) {
            foreach ($data['checks'] as $name => $check) {
                if (is_string($name) && in_array($check['status'] ?? null, self::STATUSES, true)) {
                    $metrics['checks'][$name] = $check['status'];
                }
            }
        }

        return ['valid' => true, 'status' => $data['status'], 'metrics' => $metrics ?: null];
    }
}
