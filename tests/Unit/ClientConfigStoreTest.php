<?php

namespace App\Tests\Unit;

use App\ClientConfig\ClientConfigStore;
use App\ClientConfig\InvalidClientConfig;
use App\ClientConfig\SecretBox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Yaml\Yaml;

final class ClientConfigStoreTest extends TestCase
{
    private string $dir;
    private ClientConfigStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/clients-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->store = new ClientConfigStore($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
    }

    public function testVersionedExampleIsValid(): void
    {
        $example = Yaml::parseFile(dirname(__DIR__, 2) . '/config/clients/example.yaml');
        $config = $this->store->validate($example, 'example.yaml');

        self::assertCount(2, $config['monitors']);
        self::assertSame([200], $config['monitors'][1]['expected_status']);
        self::assertSame('GET', $config['monitors'][1]['method']);
        self::assertCount(3, $config['channels']);
    }

    public function testInvalidFileIsReportedWithoutBreakingOthers(): void
    {
        $this->write('good', "client: good\nmonitors:\n  - { id: site, url: 'https://good.test/' }\n");
        $this->write('bad', "client: bad\nmonitors:\n  - { id: site, url: 'not-a-url' }\n");
        $this->write('broken', "client: [unclosed\n");
        $this->write('example', "anything: goes\n");

        $all = $this->store->all();

        self::assertSame(['good'], array_keys($all['clients']));
        self::assertArrayHasKey('bad.yaml', $all['errors']);
        self::assertStringContainsString('Invalid monitor URL', $all['errors']['bad.yaml']);
        self::assertStringContainsString('invalid YAML', $all['errors']['broken.yaml']);
        self::assertArrayNotHasKey('example.yaml', $all['errors']);
    }

    public function testPlainTextSecretIsRejected(): void
    {
        $this->write('acme', "client: acme\nais:\n  - { id: ai, webhook_url: 'https://ai.test/hook', secret: 'my-plain-secret' }\n");

        try {
            $this->store->load('acme');
            self::fail('Plain secret accepted');
        } catch (InvalidClientConfig $e) {
            self::assertStringContainsString('plain-text secrets are not accepted', $e->getMessage());
            self::assertStringNotContainsString('my-plain-secret', $e->getMessage());
        }
    }

    public function testClientMustMatchFileName(): void
    {
        $this->write('acme', "client: other\n");

        $this->expectException(InvalidClientConfig::class);
        $this->store->load('acme');
    }

    public function testChannelRequirements(): void
    {
        $this->write('acme', "client: acme\nchannels:\n  - { id: tg, type: telegram, recipients: ['123456'] }\n");

        $this->expectExceptionMessage('Telegram channel requires bot_token');
        $this->store->load('acme');
    }

    public function testSaveIsAtomicAndReloadable(): void
    {
        $box = new SecretBox(SecretBox::generateKey());
        $config = $this->store->blank('acme', 'Acme');
        $config['ais'][] = ['id' => 'ai', 'webhook_url' => 'https://ai.test/hook', 'secret' => $box->encrypt('s3cr3t-value-123456')];

        $this->store->save('acme', $config);

        self::assertSame([], glob($this->dir . '/.*.tmp'));
        $content = (string) file_get_contents($this->dir . '/acme.yaml');
        self::assertStringNotContainsString('s3cr3t-value-123456', $content);
        $loaded = (new ClientConfigStore($this->dir))->load('acme');
        self::assertSame('s3cr3t-value-123456', $box->reveal($loaded['ais'][0]['secret']));
    }

    public function testSaveRejectsInvalidConfigAndKeepsTheFile(): void
    {
        $this->write('acme', "client: acme\n");
        $before = file_get_contents($this->dir . '/acme.yaml');

        try {
            $this->store->save('acme', ['monitors' => [['id' => 'x', 'url' => 'bad']]]);
            self::fail('Invalid config saved');
        } catch (InvalidClientConfig) {
        }
        self::assertSame($before, file_get_contents($this->dir . '/acme.yaml'));
    }

    public function testSecretBoxEnvReference(): void
    {
        $_ENV['MONITOR_TEST_SECRET'] = 'from-env';
        try {
            self::assertSame('from-env', (new SecretBox())->reveal('env(MONITOR_TEST_SECRET)'));
        } finally {
            unset($_ENV['MONITOR_TEST_SECRET']);
        }
        self::assertTrue(SecretBox::isReference('env(ABC_1)'));
        self::assertFalse(SecretBox::isReference('env(lower)'));
        self::assertFalse(SecretBox::isReference('plain'));
    }

    public function testWrongKeyCannotDecrypt(): void
    {
        $value = (new SecretBox(SecretBox::generateKey()))->encrypt('x');

        $this->expectException(\RuntimeException::class);
        (new SecretBox(SecretBox::generateKey()))->reveal($value);
    }

    private function write(string $slug, string $yaml): void
    {
        file_put_contents($this->dir . '/' . $slug . '.yaml', $yaml);
    }
}
