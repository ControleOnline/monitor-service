<?php

namespace App\Monitor;

use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

/** flock() based locks in a project directory (created on demand), fine for shared hosting. */
final class LockFactoryBuilder
{
    public static function create(string $dir): LockFactory
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        return new LockFactory(new FlockStore($dir));
    }
}
