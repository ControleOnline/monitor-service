<?php

namespace App\Tests\Functional;

use App\Cache\StaleCache;
use App\Client\ClientCatalog;
use App\ClientDatabase\ClientServerCatalog;
use App\Entity\Company;
use App\Entity\Monitor;
use App\Entity\User;
use App\Monitor\Catalog;
use App\Monitor\Checker;
use App\Monitor\RunCycle;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Monitor\TargetCollector;
use App\Tests\Support\DatabaseTrait;
use App\Tests\Support\FakeHttpHandler;
use App\Version;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class MonitorRunTest extends WebTestCase
{
    use DatabaseTrait;

    private const SDK_URL = 'https://api.acme.test/health';
    private const SITE_URL = 'https://site.acme.test/';

    private KernelBrowser $client;
    private Company $acme;
    private string $token;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->resetDatabase();
        $fs = new Filesystem();
        $fs->remove(static::getContainer()->get(JsonFileStore::class)->dir());
        FakeHttpHandler::reset();

        // Configuration lives in the database: company with its token hash, one manual monitor.
        $this->acme = $this->createCompany('Acme', 'acme');
        $this->token = $this->acme->regenerateRegistrationToken();
        $this->saveConfig($this->monitor('site', self::SITE_URL), new Company('Globex', 'globex'));
    }

    public function testRegistrationIsAuthenticatedValidatedAndIdempotent(): void
    {
        $this->register(['url' => self::SDK_URL, 'name' => 'API', 'client' => 'acme'], 'wrong-token');
        self::assertResponseStatusCodeSame(401);

        $this->register(['url' => self::SDK_URL, 'name' => 'API', 'client' => 'globex']);
        self::assertResponseStatusCodeSame(403);

        $this->register(['url' => 'ftp://x', 'name' => '', 'client' => 'acme', 'password' => 'x']);
        self::assertResponseStatusCodeSame(422);

        $payload = ['url' => self::SDK_URL, 'name' => 'API', 'client' => 'acme', 'version' => '2.0.0', 'sdk' => ['name' => 'controleonline/healthcheck-sdk', 'version' => '1.0.0']];
        $this->register($payload);
        self::assertResponseStatusCodeSame(201);
        $id = json_decode((string) $this->client->getResponse()->getContent(), true)['id'];

        $this->register($payload);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($id, json_decode((string) $this->client->getResponse()->getContent(), true)['id']);
    }

    public function testRunChecksAllSourcesAndRegisteredServiceAppearsInAdmin(): void
    {
        $this->register(['url' => self::SDK_URL, 'name' => 'API Acme', 'client' => 'acme', 'version' => '2.0.0']);
        FakeHttpHandler::$routes[self::SITE_URL] = new \GuzzleHttp\Psr7\Response(200);
        FakeHttpHandler::$routes[self::SDK_URL] = FakeHttpHandler::json(['status' => 'ok', 'version' => '2.0.0', 'timestamp' => date(DATE_ATOM), 'memory' => ['process_bytes' => 1024], 'disk' => ['used_percent' => 41.5]]);

        $summary = $this->runMonitor();
        self::assertSame(2, $summary['checked']);
        self::assertSame(0, $summary['failed']);
        self::assertSame([], $summary['transitions'], 'first UP is not a transition');

        // Within min_interval nothing is due: no duplicate checks.
        $again = $this->runMonitor();
        self::assertSame(0, $again['checked']);
        self::assertCount(2, FakeHttpHandler::$requests);

        $acme = $this->acme;
        $this->client->loginUser($this->createUser('bob@acme.test', User::ROLE_USER, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/services', $acme->getId()));
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('td a', 'API Acme');

        $state = static::getContainer()->get(StateStore::class)->forClient('acme');
        $sdkId = array_key_first(array_filter($state, static fn ($s) => 'sdk' === $s['target']['source']));
        $this->client->request('GET', sprintf('/admin/company/%d/services/%s', $acme->getId(), $sdkId));
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('td', 'disk.used_percent');
    }

    public function testDownNeedsConfirmationAndRecoveryIsATransition(): void
    {
        FakeHttpHandler::$routes[self::SITE_URL] = 'down';
        $first = $this->runMonitor();
        self::assertSame(1, $first['failed']);
        self::assertSame([], $first['transitions'], 'one failure is not DOWN yet (confirm_failures = 2)');

        $this->makeDue();
        self::assertSame(['acme/site unknown->down'], $this->runMonitor()['transitions']);
        self::assertSame('connection failed', static::getContainer()->get(StateStore::class)->forClient('acme')['site']['last_result']['error']);

        $this->makeDue();
        FakeHttpHandler::$routes[self::SITE_URL] = new \GuzzleHttp\Psr7\Response(200);
        self::assertSame(['acme/site down->up'], $this->runMonitor()['transitions']);
    }

    public function testContractReportingDownCountsAsFailure(): void
    {
        $this->register(['url' => self::SDK_URL, 'name' => 'API', 'client' => 'acme']);
        FakeHttpHandler::$routes[self::SITE_URL] = new \GuzzleHttp\Psr7\Response(200);
        FakeHttpHandler::$routes[self::SDK_URL] = FakeHttpHandler::json(['status' => 'down', 'version' => '1', 'timestamp' => date(DATE_ATOM)], 503);

        self::assertSame(1, $this->runMonitor()['failed']);
    }

    public function testSimultaneousRunIsSkipped(): void
    {
        $lock = static::getContainer()->get('monitor.lock_factory')->createLock('monitor-run');
        self::assertTrue($lock->acquire());
        try {
            $summary = $this->runMonitor();
        } finally {
            $lock->release();
        }

        self::assertArrayHasKey('skipped', $summary);
        self::assertSame([], FakeHttpHandler::$requests);
    }

    public function testTimeBudgetDefersWhatDoesNotFit(): void
    {
        $c = static::getContainer();
        $cycle = new RunCycle(
            $c->get(ClientCatalog::class), $c->get(TargetCollector::class), $c->get(Checker::class), $c->get(StateStore::class),
            $c->get(ClientServerCatalog::class), $c->get(Catalog::class), $c->get(Version::class), $c->get('monitor.lock_factory'), 'test', 3,
        );
        $summary = $cycle->run();

        self::assertSame(1, $summary['due']);
        self::assertSame(0, $summary['checked']);
        self::assertSame(1, $summary['deferred']);
    }

    public function testOtherCompanyCannotSeeServices(): void
    {
        $acme = $this->acme;
        $globex = $this->em()->getRepository(Company::class)->findOneBy(['slug' => 'globex']);
        $this->client->loginUser($this->createUser('gus@globex.test', User::ROLE_COMPANY_ADMIN, $globex));

        $this->client->request('GET', sprintf('/admin/company/%d/services', $acme->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testCompanyAdminGeneratesRegistrationTokenShownOnce(): void
    {
        $acme = $this->acme;
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/settings', $acme->getId()));
        $this->client->submitForm('Gerar novo token');
        $crawler = $this->client->followRedirect();

        $token = $crawler->filter('.flash.success code')->first()->text();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        // Only the hash is stored.
        $row = $this->em()->getConnection()->fetchAssociative('SELECT * FROM companies WHERE slug = :s', ['s' => 'acme']);
        self::assertSame(Company::hashToken($token), $row['registration_token_hash']);
        self::assertStringNotContainsString($token, json_encode($row));

        // The new token works right away and the previous one stopped working.
        $this->register(['url' => self::SDK_URL, 'name' => 'API', 'client' => 'acme'], $token);
        self::assertResponseStatusCodeSame(201);
        $this->register(['url' => self::SDK_URL, 'name' => 'API', 'client' => 'acme']);
        self::assertResponseStatusCodeSame(401);

        $this->client->request('GET', sprintf('/admin/company/%d/settings', $acme->getId()));
        self::assertStringNotContainsString($token, (string) $this->client->getResponse()->getContent());
        self::assertAnySelectorTextContains('.card p', 'Token configurado');
    }

    public function testNewCompanyGetsItsTokenShownOnceAndItsAgentRegisters(): void
    {
        $this->client->loginUser($this->createUser('root@monitor.test', User::ROLE_SUPER_ADMIN, null));
        $this->client->request('GET', '/admin/companies/new');
        $this->client->submitForm('Salvar', ['company[name]' => 'Initech', 'company[slug]' => 'initech', 'company[active]' => true]);
        $initech = $this->em()->getRepository(Company::class)->findOneBy(['slug' => 'initech']);
        self::assertResponseRedirects(sprintf('/admin/company/%d/settings', $initech->getId()));

        $token = $this->client->followRedirect()->filter('.flash.success code')->first()->text();
        $this->register(['url' => 'https://initech.test/health', 'name' => 'Initech', 'client' => 'initech'], $token);
        self::assertResponseStatusCodeSame(201);

        $this->client->request('GET', sprintf('/admin/company/%d/settings', $initech->getId()));
        self::assertStringNotContainsString($token, (string) $this->client->getResponse()->getContent());
    }

    public function testDisabledCompanyTokenIsRejected(): void
    {
        $this->acme->setActive(false);
        $this->saveConfig();

        $this->register(['url' => self::SDK_URL, 'name' => 'API', 'client' => 'acme']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testCycleReadsTheDatabaseThroughTheCatalogCache(): void
    {
        FakeHttpHandler::$routes[self::SITE_URL] = new \GuzzleHttp\Psr7\Response(200);
        FakeHttpHandler::$routes['https://new.acme.test/'] = new \GuzzleHttp\Psr7\Response(200);
        self::assertSame(1, $this->runMonitor()['services']);

        // A row written behind the admin's back is not seen while the cached catalog is fresh...
        $connection = $this->em()->getConnection();
        $connection->insert('monitors', [
            'company_id' => $this->acme->getId(), 'code' => 'new', 'name' => 'New', 'url' => 'https://new.acme.test/', 'method' => 'GET',
            'timeout' => 5, 'expected_status' => '[200]', 'min_interval' => 60, 'source' => 'manual', 'contract' => 0, 'enabled' => 1,
        ]);
        self::assertSame(1, $this->runMonitor()['services']);

        // ...and is picked up once the cache is dropped (the admin does it on every change, the TTL otherwise).
        static::getContainer()->get(ClientCatalog::class)->invalidate();
        $summary = $this->runMonitor();
        self::assertSame(2, $summary['services']);
        self::assertSame(1, $summary['checked']);

        // Database broken or down when the TTL expires: the last good copy keeps the monitor running.
        $expired = new ClientCatalog(static::getContainer()->get(StaleCache::class), $connection, 0);
        $this->dropTable('monitors');
        self::assertCount(2, $expired->all()['acme']['monitors']);
        self::assertArrayHasKey(ClientCatalog::CACHE_KEY, $expired->errors());
    }

    public function testDisabledMonitorAndDisabledCompanyAreNotChecked(): void
    {
        $site = $this->em()->getRepository(Monitor::class)->findOneBy(['code' => 'site']);
        $site->setEnabled(false);
        $this->saveConfig();
        self::assertSame(0, $this->runMonitor()['services']);

        $site->setEnabled(true);
        $this->acme->setActive(false);
        $this->saveConfig();
        $summary = $this->runMonitor();
        self::assertSame(0, $summary['services']);
        self::assertSame(1, $summary['clients'], 'only globex is active');
    }

    private function monitor(string $code, string $url): Monitor
    {
        return (new Monitor($this->acme))->setCode($code)->setName(ucfirst($code))->setUrl($url)->setMinInterval(60);
    }

    private function dropTable(string $table): void
    {
        $this->em()->getConnection()->executeStatement('DROP TABLE ' . $table);
    }

    private function register(array $payload, ?string $token = null): void
    {
        $this->client->request('POST', '/monitor/register', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . ($token ?? $this->token), 'CONTENT_TYPE' => 'application/json'], content: json_encode($payload));
    }

    /** @return array<string, mixed> */
    private function runMonitor(): array
    {
        $this->client->request('GET', '/monitor/run', server: ['HTTP_AUTHORIZATION' => 'Bearer test-token']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function makeDue(): void
    {
        static::getContainer()->get(JsonFileStore::class)->update('state', 'acme', static function (array $all): array {
            foreach ($all as &$s) {
                $s['last_check_at'] -= 3600;
            }

            return $all;
        });
    }
}
