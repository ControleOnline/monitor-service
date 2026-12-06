<?php

namespace App\Tests\Functional;

use App\Cache\StaleCache;
use App\ClientConfig\SecretBox;
use App\Entity\ClientDatabase;
use App\Entity\User;
use App\Tests\Support\DatabaseTrait;
use App\Tests\Support\FakeClientConnectionFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ClientDatabaseTest extends WebTestCase
{
    use DatabaseTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->resetDatabase();
        $projectDir = static::getContainer()->getParameter('kernel.project_dir');
        (new Filesystem())->remove([$projectDir . '/var/monitor/cache', $projectDir . '/var/test-clients', $projectDir . '/var/test-monitor']);
        FakeClientConnectionFactory::seed($projectDir . '/var/test-client.db');
    }

    public function testCompanyAdminRegistersDatabaseTestsAndSeesServices(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('GET', sprintf('/admin/company/%d/database', $acme->getId()));
        $this->client->submitForm('Salvar', [
            'client_database[host]' => 'mysql.acme.test', 'client_database[port]' => '3306',
            'client_database[dbName]' => 'acme_master', 'client_database[username]' => 'monitor_ro',
            'client_database[plainPassword]' => 'db-password-xyz', 'client_database[urlTemplate]' => 'https://{app_host}/health',
            'client_database[onlyInstalled]' => true,
        ]);
        self::assertResponseRedirects();

        $stored = $this->em()->getRepository(ClientDatabase::class)->findOneBy(['company' => $acme]);
        self::assertStringStartsWith('enc:v1:', $stored->getPasswordEncrypted());
        self::assertSame('db-password-xyz', static::getContainer()->get(SecretBox::class)->reveal($stored->getPasswordEncrypted()));

        $crawler = $this->client->request('GET', sprintf('/admin/company/%d/database', $acme->getId()));
        self::assertStringNotContainsString('db-password-xyz', (string) $this->client->getResponse()->getContent());
        $this->client->submitForm('Testar conexão');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.flash.success', '1 serviço(s)');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('https://app.acme.test/health', $html);
        self::assertStringNotContainsString('pending.acme.test', $html, 'only installed tenancies');
        self::assertStringNotContainsString('db-internal.local', $html, 'server host is never read');
        self::assertStringNotContainsString('server-password', $html);
    }

    public function testRunUsesCacheAndSurvivesClientDatabaseDown(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->createDatabase($acme);

        $summary = $this->runMonitor();
        self::assertSame(1, $summary['services']);
        $connections = FakeClientConnectionFactory::$connections;

        // Within the TTL the client database is not queried again.
        $this->runMonitor();
        self::assertSame($connections, FakeClientConnectionFactory::$connections);

        // TTL expired and database down: last cache keeps the monitor running, error recorded without secrets.
        static::getContainer()->get(StaleCache::class)->put('servers.acme', [['id' => 'tenancy-1', 'name' => 'app.acme.test', 'url' => 'https://app.acme.test/', 'source' => 'database']]);
        $this->expireCache('servers.acme');
        FakeClientConnectionFactory::$down = true;

        $this->client->request('GET', '/monitor/run?token=test-token');
        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        $summary = json_decode($body, true);
        self::assertSame(1, $summary['services']);
        self::assertArrayHasKey('servers.acme', $summary['sourceErrors']);
        self::assertStringNotContainsString('super-secret', $body);
        self::assertStringNotContainsString('secret-user', $body);
    }

    public function testFailedTestShowsSafeMessage(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->createDatabase($acme);
        FakeClientConnectionFactory::$down = true;
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('GET', sprintf('/admin/company/%d/database', $acme->getId()));
        $this->client->submitForm('Testar conexão');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.flash.error', 'Não foi possível conectar');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('super-secret', $html);
        self::assertStringNotContainsString('secret-user', $html);
    }

    public function testOtherCompanyCannotSeeDatabase(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $globex = $this->createCompany('Globex', 'globex');
        $this->client->loginUser($this->createUser('gus@globex.test', User::ROLE_COMPANY_ADMIN, $globex));

        $this->client->request('GET', sprintf('/admin/company/%d/database', $acme->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    private function createDatabase($company): void
    {
        $db = (new ClientDatabase($company))->setHost('mysql.acme.test')->setDbName('acme')->setUsername('ro')
            ->setPasswordEncrypted(static::getContainer()->get(SecretBox::class)->encrypt('pw'));
        $this->em()->persist($db);
        $this->em()->flush();
    }

    /** @return array<string, mixed> */
    private function runMonitor(): array
    {
        $this->client->request('GET', '/monitor/run?token=test-token');
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function expireCache(string $key): void
    {
        $pool = static::getContainer()->get('monitor.disk_cache');
        foreach ([$key] as $k) {
            $normalized = preg_replace('/[^A-Za-z0-9_.]/', '_', $k) . '.' . substr(hash('sha256', $k), 0, 8);
            $item = $pool->getItem($normalized);
            $entry = $item->get();
            $entry['storedAt'] = 0;
            $pool->save($item->set($entry));
        }
    }
}
