<?php

namespace App\Client;

use App\Entity\Channel;
use App\Entity\CompanyItem;
use App\Entity\Monitor;
use App\Security\SecretBox;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * One-time import of the old config/clients/<client>.yaml files into the database (run by the migration
 * that created the tables). Existing rows always win: running it twice inserts nothing new. Each file that
 * was fully imported is deleted, so no client configuration file is left on the server.
 *
 * The report lines never contain secret values.
 */
final class LegacyClientImporter
{
    public function __construct(
        private readonly Connection $connection,
        private readonly SecretBox $box,
        private readonly string $dir,
        private readonly bool $deleteImported = true,
    ) {
    }

    /** @return list<string> report lines */
    public function import(): array
    {
        if (!is_dir($this->dir)) {
            return [];
        }

        $report = [];
        foreach (glob($this->dir . '/*.yaml') ?: [] as $path) {
            $slug = basename($path, '.yaml');
            if (str_starts_with($slug, 'example')) {
                $this->delete($path);
                continue;
            }
            try {
                $raw = Yaml::parseFile($path);
                if (!is_array($raw) || !preg_match('/^[a-z0-9][a-z0-9-]{0,59}$/', $slug)) {
                    throw new \UnexpectedValueException('invalid file');
                }
                $report[] = sprintf('%s.yaml: %s', $slug, $this->importClient($slug, $raw));
                $this->delete($path);
            } catch (ParseException|\UnexpectedValueException $e) {
                $report[] = sprintf('%s.yaml: not imported (%s); fix it and register it in the admin.', $slug, $e instanceof ParseException ? 'invalid YAML' : $e->getMessage());
            }
        }
        if ($this->deleteImported && [] === array_diff(scandir($this->dir) ?: [], ['.', '..'])) {
            @rmdir($this->dir);
        }

        return $report;
    }

    /** @param array<string, mixed> $raw */
    private function importClient(string $slug, array $raw): string
    {
        $companyId = $this->companyId($slug, is_string($raw['name'] ?? null) && '' !== trim($raw['name']) ? trim($raw['name']) : $slug);
        $counts = ['monitors' => 0, 'ais' => 0, 'channels' => 0, 'skipped' => 0];

        $hash = $raw['registration']['token_hash'] ?? null;
        if (is_string($hash) && preg_match('/^sha256:[0-9a-f]{64}$/', $hash)) {
            $this->connection->executeStatement(
                'UPDATE ' . $this->table('companies') . ' SET registration_token_hash = :hash WHERE id = :id AND registration_token_hash IS NULL',
                ['hash' => $hash, 'id' => $companyId],
            );
        }

        $alerts = is_array($raw['alerts'] ?? null) ? $raw['alerts'] : [];
        if (!$this->exists($this->table('alert_policies'), $companyId)) {
            $this->connection->insert($this->table('alert_policies'), [
                'company_id' => $companyId,
                'confirm_failures' => max(1, min(10, (int) ($alerts['confirm_failures'] ?? 2))),
                'notify_recovery' => (bool) ($alerts['notify_recovery'] ?? true),
                'min_seconds_between_alerts' => max(0, (int) ($alerts['min_seconds_between_alerts'] ?? 900)),
            ], ['notify_recovery' => ParameterType::BOOLEAN]);
        }

        foreach ($this->items($raw, 'monitors') as $m) {
            $url = $m['url'] ?? null;
            if (!$this->isHttpUrl($url) || $this->exists($this->table('monitors'), $companyId, $m['id'])) {
                ++$counts['skipped'];
                continue;
            }
            $expected = $m['expected_status'] ?? [200];
            $this->connection->insert($this->table('monitors'), [
                'company_id' => $companyId,
                'code' => $m['id'],
                'name' => (string) ($m['name'] ?? ''),
                'url' => $url,
                'method' => in_array($m['method'] ?? 'GET', Monitor::METHODS, true) ? ($m['method'] ?? 'GET') : 'GET',
                'timeout' => max(1, min(30, (int) ($m['timeout'] ?? 10))),
                'expected_status' => json_encode(array_values(array_map('intval', is_array($expected) ? $expected : [$expected]))),
                'min_interval' => max(30, (int) ($m['min_interval'] ?? 60)),
                'source' => in_array($m['source'] ?? 'manual', Monitor::SOURCES, true) ? ($m['source'] ?? 'manual') : 'manual',
                'contract' => (bool) ($m['contract'] ?? false),
                'enabled' => (bool) ($m['enabled'] ?? true),
            ], ['contract' => ParameterType::BOOLEAN, 'enabled' => ParameterType::BOOLEAN]);
            ++$counts['monitors'];
        }

        foreach ($this->items($raw, 'ais') as $ai) {
            $secret = $this->secret($ai['secret'] ?? null);
            if (!$this->isHttpUrl($ai['webhook_url'] ?? null, true) || null === $secret || $this->exists($this->table('ai_providers'), $companyId, $ai['id'])) {
                ++$counts['skipped'];
                continue;
            }
            $this->connection->insert($this->table('ai_providers'), [
                'company_id' => $companyId,
                'code' => $ai['id'],
                'name' => (string) ($ai['name'] ?? ''),
                'webhook_url' => $ai['webhook_url'],
                'secret_encrypted' => $secret,
                'enabled' => (bool) ($ai['enabled'] ?? true),
            ], ['enabled' => ParameterType::BOOLEAN]);
            ++$counts['ais'];
        }

        foreach ($this->items($raw, 'channels') as $c) {
            $recipients = array_values(array_map('strval', is_array($c['recipients'] ?? null) ? $c['recipients'] : []));
            if (!in_array($c['type'] ?? null, Channel::TYPES, true) || [] === $recipients || $this->exists($this->table('channels'), $companyId, $c['id'])) {
                ++$counts['skipped'];
                continue;
            }
            $this->connection->insert($this->table('channels'), [
                'company_id' => $companyId,
                'code' => $c['id'],
                'type' => $c['type'],
                'name' => (string) ($c['name'] ?? ''),
                'recipients' => json_encode($recipients),
                'enabled' => (bool) ($c['enabled'] ?? true),
                'bot_token_encrypted' => $this->secret($c['bot_token'] ?? null),
                'provider' => in_array($c['provider'] ?? 'unofficial', Channel::PROVIDERS, true) ? ($c['provider'] ?? 'unofficial') : 'unofficial',
                'server_url' => $c['server_url'] ?? null,
                'api_key_encrypted' => $this->secret($c['api_key'] ?? null),
                'origin_number' => isset($c['origin_number']) ? (string) $c['origin_number'] : null,
                'phone_number_id' => isset($c['phone_number_id']) ? (string) $c['phone_number_id'] : null,
            ], ['enabled' => ParameterType::BOOLEAN]);
            ++$counts['channels'];
        }

        return sprintf('imported %d monitor(s), %d AI(s), %d channel(s); %d item(s) skipped (invalid or already present).', $counts['monitors'], $counts['ais'], $counts['channels'], $counts['skipped']);
    }

    private function companyId(string $slug, string $name): int
    {
        $id = $this->connection->fetchOne('SELECT id FROM ' . $this->table('companies') . ' WHERE slug = :slug', ['slug' => $slug]);
        if (false !== $id) {
            return (int) $id;
        }
        $this->connection->insert($this->table('companies'), [
            'name' => mb_substr($name, 0, 120),
            'slug' => $slug,
            'active' => true,
            'created_at' => date('Y-m-d H:i:s'),
        ], ['active' => ParameterType::BOOLEAN]);

        return (int) $this->connection->lastInsertId();
    }

    private function exists(string $table, int $companyId, ?string $code = null): bool
    {
        $sql = sprintf('SELECT COUNT(*) FROM %s WHERE company_id = :company', $table) . (null === $code ? '' : ' AND code = :code');

        return (int) $this->connection->fetchOne($sql, array_filter(['company' => $companyId, 'code' => $code], static fn ($v) => null !== $v)) > 0;
    }

    /**
     * Valid list items of a section (entries without a usable id are dropped).
     *
     * @param array<string, mixed> $raw
     * @return list<array<string, mixed>>
     */
    private function items(array $raw, string $section): array
    {
        $items = [];
        foreach (is_array($raw[$section] ?? null) ? $raw[$section] : [] as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && preg_match(CompanyItem::CODE_PATTERN, $item['id'])) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * Keeps enc:v1: values, encrypts env(NAME) values when the variable is available (otherwise keeps the
     * reference, which SecretBox still resolves). Anything else is dropped.
     */
    private function secret(mixed $value): ?string
    {
        if (!is_string($value) || '' === $value) {
            return null;
        }
        if (str_starts_with($value, 'enc:v1:')) {
            return $value;
        }
        if (1 === preg_match('/^env\([A-Z][A-Z0-9_]*\)$/', $value)) {
            try {
                return $this->box->isConfigured() ? $this->box->encrypt($this->box->reveal($value)) : $value;
            } catch (\RuntimeException) {
                return $value;
            }
        }

        return null;
    }

    private function isHttpUrl(mixed $v, bool $httpsOnly = false): bool
    {
        if (!is_string($v) || false === filter_var($v, FILTER_VALIDATE_URL)) {
            return false;
        }
        $scheme = parse_url($v, PHP_URL_SCHEME);

        return $httpsOnly ? 'https' === $scheme : in_array($scheme, ['http', 'https'], true);
    }

    private function delete(string $path): void
    {
        if ($this->deleteImported) {
            @unlink($path);
        }
    }

    /** Table name: monitor_<name> since monitor-service#47, the old name while older migrations run. */
    private function table(string $name): string
    {
        return $this->connection->createSchemaManager()->tablesExist(['monitor_' . $name]) ? 'monitor_' . $name : $name;
    }
}
