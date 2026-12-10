<?php

namespace App\Tests\Functional;

use App\Client\ClientCatalog;
use App\Client\LegacyClientImporter;
use App\Entity\Company;
use App\Security\SecretBox;
use App\Tests\Support\DatabaseTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class LegacyClientImporterTest extends KernelTestCase
{
    use DatabaseTrait;

    private string $dir;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->resetDatabase();
        $this->dir = sys_get_temp_dir() . '/legacy-clients-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->dir);
        unset($_ENV['LEGACY_WA_KEY']);
        parent::tearDown();
    }

    public function testOldYamlFilesAreImportedOnceAndDeleted(): void
    {
        $box = static::getContainer()->get(SecretBox::class);
        $tokenHash = Company::hashToken('legacy-token');
        $aiSecret = $box->encrypt('legacy-ai-secret-0123');
        $_ENV['LEGACY_WA_KEY'] = 'legacy-whatsapp-key';
        $this->createCompany('Acme Existing', 'acme');

        file_put_contents($this->dir . '/acme.yaml', <<<YAML
            client: acme
            name: Acme
            registration: { token_hash: '$tokenHash' }
            alerts: { confirm_failures: 3, notify_recovery: false, min_seconds_between_alerts: 120 }
            monitors:
              - { id: site, name: Site, url: 'https://site.acme.test/', expected_status: [200, 301], min_interval: 90, contract: true }
              - { id: broken, url: 'not-a-url' }
            ais:
              - { id: investigator, webhook_url: 'https://ai.acme.test/hook', secret: '$aiSecret' }
            channels:
              - { id: mail, type: email, recipients: [ops@acme.test] }
              - { id: wa, type: whatsapp, provider: unofficial, server_url: 'https://wa.acme.test', origin_number: '5511900000002', api_key: env(LEGACY_WA_KEY), recipients: ['5511900000001'] }
            YAML);
        file_put_contents($this->dir . '/globex.yaml', "client: globex\nname: Globex\n");
        file_put_contents($this->dir . '/broken.yaml', "client: [unclosed\n");
        file_put_contents($this->dir . '/example.yaml', "client: example\n");

        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $report = (new LegacyClientImporter($connection, $box, $this->dir))->import();

        self::assertCount(3, $report);
        self::assertStringNotContainsString('legacy', implode("\n", $report));
        self::assertSame(['broken.yaml'], array_values(array_diff(scandir($this->dir), ['.', '..'])), 'imported files are deleted, the broken one is kept');

        $clients = static::getContainer()->get(ClientCatalog::class)->all();
        self::assertSame(['acme', 'globex'], array_keys($clients));
        $acme = $clients['acme'];
        self::assertSame('Acme Existing', $acme['name'], 'the existing company is kept');
        self::assertSame(['confirm_failures' => 3, 'notify_recovery' => false, 'min_seconds_between_alerts' => 120], $acme['alerts']);
        self::assertCount(1, $acme['monitors']);
        self::assertSame([200, 301], $acme['monitors'][0]['expected_status']);
        self::assertTrue($acme['monitors'][0]['contract']);
        self::assertSame('legacy-ai-secret-0123', $box->reveal($acme['ais'][0]['secret']));
        $wa = array_values(array_filter($acme['channels'], static fn ($c) => 'wa' === $c['id']))[0];
        self::assertStringStartsWith('enc:v1:', $wa['api_key'], 'env() secrets are encrypted on import');
        self::assertSame('legacy-whatsapp-key', $box->reveal($wa['api_key']));
        self::assertSame($tokenHash, $connection->fetchOne("SELECT registration_token_hash FROM monitor_companies WHERE slug = 'acme'"));

        // Running again (e.g. the broken file was fixed) never duplicates rows.
        file_put_contents($this->dir . '/acme.yaml', "client: acme\nmonitors:\n  - { id: site, url: 'https://changed.acme.test/' }\n");
        (new LegacyClientImporter($connection, $box, $this->dir))->import();
        self::assertSame(1, (int) $connection->fetchOne('SELECT COUNT(*) FROM monitor_monitors'));
        self::assertSame('https://site.acme.test/', $connection->fetchOne('SELECT url FROM monitor_monitors'));
    }

    public function testMissingDirectoryIsANoop(): void
    {
        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        $box = static::getContainer()->get(SecretBox::class);

        self::assertSame([], (new LegacyClientImporter($connection, $box, $this->dir . '/missing'))->import());
    }
}
