<?php

namespace App;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Application version, read from the VERSION file bumped on each release. */
final class Version
{
    private ?string $version = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    public function get(): string
    {
        return $this->version ??= trim((string) @file_get_contents($this->projectDir . '/VERSION')) ?: 'unknown';
    }
}
