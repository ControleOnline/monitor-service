<?php

namespace App\Tests\Functional;

use App\Cache\StaleCache;
use App\Security\SecretBox;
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

    public function testServersWithHealthUriAreChecked(): void
    {
        $path = static::getContainer()->getParameter('kernel.project_dir') . '/var/test-client.db';
        $c = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $c->executeStatement('ALTER TABLE servers ADD COLUMN health_uri VARCHAR(2048)');
        $c->executeStatement("INSERT INTO servers (id, driver, host, user, password, health_uri) VALUES (2, 'ssh', 'ssh-internal.local', 'u', 'p', 'https://status.acme.test/health'), (3, 'ftp', 'ftp-internal.local', 'u', 'p', 'ftp://files.acme.test/'), (4, 'ssh', 'x.local', 'u', 'p', '')");
        $c->close();

        $services = static::getContainer()->get(\App\ClientDatabase\ServerReader::class)->read([
            'host' => 'mysql.acme.test', 'port' => 3306, 'db_name' => 'acme_master', 'username' => 'ro', 'password' => '',
            'url_template' => 'https://{app_host}/health', 'only_installed' => true,
        ]);

        $byId = array_column($services, null, 'id');
        self::assertSame(['tenancy-1', 'server-2'], array_keys($byId));
        self::assertSame('https://status.acme.test/health', $byId['server-2']['url']);
        self::assertSame('status.acme.test', $byId['server-2']['name']);
        self::assertSame('ssh', $byId['server-2']['server_driver']);
    }

    public function testTenanciesWithMonitoredZeroAreListedButNotChecked(): void
    {
        $path = static::getContainer()->getParameter('kernel.project_dir') . '/var/test-client.db';
        $c = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $c->executeStatement('ALTER TABLE tenancies ADD COLUMN monitored TINYINT(1) NOT NULL DEFAULT 1');
        $c->executeStatement("INSERT INTO tenancies (id, app_host, server_id, installation_status, monitored) VALUES (4, 'android.acme.test', 1, 'installed', 0)");
        $c->close();

        $acme = $this->createCompany('Acme', 'acme');
        $this->createDatabase($acme);

        // Only tenancy-1 is checked: tenancy-4 is read but has monitored = 0.
        $summary = $this->runMonitor();
        self::assertSame(1, $summary['services']);
        self::assertSame(1, $summary['checked']);

        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/services', $acme->getId()));
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('app.acme.test', $html);
        self::assertStringNotContainsString('android.acme.test', $html);
        self::assertStringContainsString('Não monitorados (1)', $html);

        $this->client->request('GET', sprintf('/admin/company/%d/services?tab=unmonitored', $acme->getId()));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('android.acme.test', $html);
        self::assertStringNotContainsString('DOWN', $html);
    }

    public function testMonitorFrequencyIsTheMinimumIntervalBetweenChecks(): void
    {
        $path = static::getContainer()->getParameter('kernel.project_dir') . '/var/test-client.db';
        $c = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $c->executeStatement('ALTER TABLE tenancies ADD COLUMN monitor_frequency INTEGER NOT NULL DEFAULT 1');
        $c->executeStatement('ALTER TABLE servers ADD COLUMN monitor_frequency INTEGER NOT NULL DEFAULT 1');
        $c->executeStatement('ALTER TABLE servers ADD COLUMN health_uri VARCHAR(2048)');
        $c->executeStatement('UPDATE tenancies SET monitor_frequency = 5 WHERE id = 1');
        $c->executeStatement("INSERT INTO servers (id, driver, host, user, password, health_uri, monitor_frequency) VALUES (2, 'ssh', 'x.local', 'u', 'p', 'https://status.acme.test/health', 15), (3, 'ssh', 'y.local', 'u', 'p', 'https://ia.acme.test/api/health', 1)");
        $c->close();

        $acme = $this->createCompany('Acme', 'acme');
        $this->createDatabase($acme);
        $summary = $this->runMonitor();
        self::assertSame(3, $summary['checked']);

        $states = static::getContainer()->get(\App\Monitor\StateStore::class)->forClient('acme');
        self::assertSame(300, $states['tenancy-1']['target']['min_interval']);
        self::assertSame(900, $states['server-2']['target']['min_interval']);
        self::assertTrue($states['server-2']['target']['contract'], '/health speaks the SDK contract');
        self::assertFalse($states['server-3']['target']['contract'], '/api/health is a plain HTTP check');

        // Next cron minute: only the 1 minute server could be due, never the 5 and 15 minute ones.
        $summary = $this->runMonitor();
        self::assertLessThanOrEqual(1, $summary['due']);

        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/services', $acme->getId()));
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('a cada 5 min', $html);
        self::assertStringContainsString('a cada 15 min', $html);
    }

    public function testWithoutMonitoredColumnEveryTenancyIsMonitored(): void
    {
        $services = static::getContainer()->get(\App\ClientDatabase\ServerReader::class)->read([
            'host' => 'mysql.acme.test', 'port' => 3306, 'db_name' => 'acme_master', 'username' => 'ro', 'password' => '',
            'url_template' => 'https://{app_host}/health', 'only_installed' => false,
        ]);

        self::assertSame(['tenancy-1', 'tenancy-2'], array_column($services, 'id'));
        self::assertSame([true, true], array_column($services, 'monitored'));
        self::assertSame([1, 1], array_column($services, 'frequency'));
    }

    public function testTenancyWithoutTypeIsGuessedAndApiIsCheckedOnHealth(): void
    {
        $path = static::getContainer()->getParameter('kernel.project_dir') . '/var/test-client.db';
        $c = \Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $c->executeStatement("INSERT INTO tenancies (id, app_host, server_id, installation_status) VALUES (9, 'api.acme.test', 1, 'installed')");
        $c->close();
        $services = static::getContainer()->get(\App\ClientDatabase\ServerReader::class)->read([
            'host' => 'mysql.acme.test', 'port' => 3306, 'db_name' => 'acme_master', 'username' => 'ro', 'password' => '',
            'url_template' => 'https://{app_host}/', 'only_installed' => true,
        ]);
        $byId = array_column($services, null, 'id');

        self::assertSame(['api', 'https://api.acme.test/health'], [$byId['tenancy-9']['type'], $byId['tenancy-9']['url']]);
        self::assertSame(['app', 'https://app.acme.test/'], [$byId['tenancy-1']['type'], $byId['tenancy-1']['url']]);
    }

    public function testServiceListIsReadAgainAfterTheCompanyOrGlobalInterval(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->createDatabase($acme);
        $this->runMonitor();
        $connections = FakeClientConnectionFactory::$connections;

        // Global default (1 hour): a 10 minute old list is still used.
        $this->ageCache('servers.acme', 600);
        $this->ageCache('client_databases', 0);
        $this->runMonitor();
        self::assertSame($connections, FakeClientConnectionFactory::$connections);

        // Company interval of 5 minutes: the same list is now too old and the database is read again.
        $db = $this->em()->getRepository(ClientDatabase::class)->findOneBy(['company' => $acme]);
        $this->em()->flush($db->setRefreshMinutes(5));
        static::getContainer()->get(\App\ClientDatabase\ClientServerCatalog::class)->invalidate('acme');
        $this->runMonitor();
        $connections = FakeClientConnectionFactory::$connections;
        $this->ageCache('servers.acme', 600);
        $this->ageCache('client_databases', 0);
        $this->runMonitor();
        self::assertSame($connections + 1, FakeClientConnectionFactory::$connections);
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

        $this->client->request('GET', '/monitor/run');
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
        $this->client->request('GET', '/monitor/run');
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function ageCache(string $key, int $seconds): void
    {
        $pool = static::getContainer()->get('monitor.disk_cache');
        $normalized = preg_replace('/[^A-Za-z0-9_.]/', '_', $key) . '.' . substr(hash('sha256', $key), 0, 8);
        $item = $pool->getItem($normalized);
        $entry = $item->get();
        $entry['storedAt'] = time() - $seconds;
        $pool->save($item->set($entry));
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
