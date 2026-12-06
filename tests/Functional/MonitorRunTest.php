<?php

namespace App\Tests\Functional;

use App\ClientConfig\ClientConfigStore;
use App\ClientDatabase\ClientServerCatalog;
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

    private const TOKEN = 'acme-registration-token-0123456789';
    private const SDK_URL = 'https://api.acme.test/health';
    private const SITE_URL = 'https://site.acme.test/';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->resetDatabase();
        $fs = new Filesystem();
        $fs->remove(static::getContainer()->get(ClientConfigStore::class)->dir());
        $fs->remove(static::getContainer()->get(JsonFileStore::class)->dir());
        FakeHttpHandler::reset();

        $store = static::getContainer()->get(ClientConfigStore::class);
        $config = $store->blank('acme', 'Acme');
        $config['registration']['token_hash'] = 'sha256:' . hash('sha256', self::TOKEN);
        $config['monitors'][] = ['id' => 'site', 'name' => 'Site', 'url' => self::SITE_URL, 'min_interval' => 60];
        $store->save('acme', $config);
        $store->save('globex', $store->blank('globex'));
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

        $acme = $this->createCompany('Acme', 'acme');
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
            $c->get(ClientConfigStore::class), $c->get(TargetCollector::class), $c->get(Checker::class), $c->get(StateStore::class),
            $c->get(ClientServerCatalog::class), $c->get(Catalog::class), $c->get(Version::class), $c->get('monitor.lock_factory'), 'test', 3,
        );
        $summary = $cycle->run();

        self::assertSame(1, $summary['due']);
        self::assertSame(0, $summary['checked']);
        self::assertSame(1, $summary['deferred']);
    }

    public function testOtherCompanyCannotSeeServices(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $globex = $this->createCompany('Globex', 'globex');
        $this->client->loginUser($this->createUser('gus@globex.test', User::ROLE_COMPANY_ADMIN, $globex));

        $this->client->request('GET', sprintf('/admin/company/%d/services', $acme->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testCompanyAdminGeneratesRegistrationTokenShownOnce(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/settings', $acme->getId()));
        $this->client->submitForm('Gerar novo token');
        $crawler = $this->client->followRedirect();

        $token = $crawler->filter('.flash.success code')->first()->text();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        $file = (string) file_get_contents(static::getContainer()->get(ClientConfigStore::class)->dir() . '/acme.yaml');
        self::assertStringNotContainsString($token, $file);

        $this->register(['url' => self::SDK_URL, 'name' => 'API', 'client' => 'acme'], $token);
        self::assertResponseStatusCodeSame(201);

        $this->client->request('GET', sprintf('/admin/company/%d/settings', $acme->getId()));
        self::assertStringNotContainsString($token, (string) $this->client->getResponse()->getContent());
    }

    private function register(array $payload, string $token = self::TOKEN): void
    {
        $this->client->request('POST', '/monitor/register', server: ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'CONTENT_TYPE' => 'application/json'], content: json_encode($payload));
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
