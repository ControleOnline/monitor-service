<?php

namespace App\ClientConfig;

final class InvalidClientConfig extends \RuntimeException
{
    public function __construct(public readonly string $configFile, string $reason)
    {
        parent::__construct(sprintf('%s: %s', $configFile, $reason));
    }
}
