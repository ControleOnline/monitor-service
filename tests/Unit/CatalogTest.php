<?php

namespace App\Tests\Unit;

use App\Cache\StaleCache;
use App\Monitor\Catalog;
use App\Monitor\CatalogSourceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Filesystem\Filesystem;

final class CatalogTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/monitor-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testSecondRunWithinTtlDoesNotQueryTheSource(): void
    {
        $source = new CountingSource();
        $catalog = $this->catalog($source, 300);

        self::assertSame(['counting' => [['url' => 'https://a.test']]], $catalog->load());
        // New instances simulate a new HTTP request reading the same disk cache.
        $this->catalog($source, 300)->load();
        $this->catalog($source, 300)->load();

        self::assertSame(1, $source->calls);
    }

    public function testExpiredTtlQueriesAgain(): void
    {
        $source = new CountingSource();
        $this->catalog($source, 0)->load();
        $this->catalog($source, 0)->load();

        self::assertSame(2, $source->calls);
    }

    public function testFailingSourceServesLastCachedValue(): void
    {
        $source = new CountingSource();
        $this->catalog($source, 0)->load();

        $source->fail = true;
        $catalog = $this->catalog($source, 0);

        self::assertSame(['counting' => [['url' => 'https://a.test']]], $catalog->load());
        self::assertSame(['catalog.counting' => \RuntimeException::class], $catalog->errors());
    }

    public function testFailingSourceWithoutCacheReturnsEmpty(): void
    {
        $source = new CountingSource();
        $source->fail = true;

        self::assertSame(['counting' => []], $this->catalog($source, 300)->load());
    }

    private function catalog(CatalogSourceInterface $source, int $ttl): Catalog
    {
        $cache = new StaleCache(new FilesystemAdapter('monitor', 0, $this->dir), new NullLogger());

        return new Catalog([$source], $cache, $ttl);
    }
}

final class CountingSource implements CatalogSourceInterface
{
    public int $calls = 0;
    public bool $fail = false;

    public function name(): string
    {
        return 'counting';
    }

    public function load(): array
    {
        ++$this->calls;
        if ($this->fail) {
            throw new \RuntimeException('mysql://user:secret@host is down');
        }

        return [['url' => 'https://a.test']];
    }
}
