<?php

namespace App\Monitor;

/** Outcome of one HTTP check. $error is a short safe reason, never a raw exception message. */
final class CheckResult
{
    /** @param array<string, mixed>|null $metrics */
    public function __construct(
        public readonly bool $ok,
        public readonly ?int $httpStatus,
        public readonly int $responseMs,
        public readonly ?string $error = null,
        public readonly ?bool $contractValid = null,
        public readonly ?string $reportStatus = null,
        public readonly ?array $metrics = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'ok' => $this->ok,
            'http_status' => $this->httpStatus,
            'response_ms' => $this->responseMs,
            'error' => $this->error,
            'contract_valid' => $this->contractValid,
            'report_status' => $this->reportStatus,
            'metrics' => $this->metrics,
        ], static fn ($v) => null !== $v);
    }
}
