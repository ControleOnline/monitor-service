<?php

namespace App\Monitor;

/** One service to check, whatever its source (admin monitor, SDK registration or client database). */
final class Target
{
    /** @param list<int> $expectedStatus */
    public function __construct(
        public readonly string $client,
        public readonly string $id,
        public readonly string $name,
        public readonly string $url,
        public readonly string $source,
        public readonly string $method = 'GET',
        public readonly int $timeout = 10,
        public readonly array $expectedStatus = [200],
        public readonly int $minInterval = 60,
        public readonly bool $contract = false,
        /** monitor_type of the tenancy/server (wordpress, api, app...), when the client database has it. */
        public readonly ?string $type = null,
        /** Webhook receipt check: fail when the last received webhook is older than this (seconds). */
        public readonly ?int $webhookMaxAgeSeconds = null,
    ) {
    }

    public function key(): string
    {
        return $this->client . '/' . $this->id;
    }

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'url' => \App\Alert\SafeText::url($this->url), // display only: no user info or query string (may hold tokens)
            'source' => $this->source,
            'method' => $this->method,
            'contract' => $this->contract,
            'min_interval' => $this->minInterval,
            'type' => $this->type,
            'webhook_max_age_seconds' => $this->webhookMaxAgeSeconds,
        ];
    }
}
