<?php

namespace App\Tests\Functional;

use App\Alert\AiWebhookNotifier;
use App\Alert\AlertDispatcher;
use App\Alert\CircuitBreaker;
use App\Client\ClientCatalog;
use App\Entity\AiProvider;
use App\Entity\AlertPolicy;
use App\Entity\Channel;
use App\Entity\Company;
use App\Entity\Monitor;
use App\Security\SecretBox;
use App\Entity\User;
use App\Monitor\StateStore;
use App\Monitor\Storage\JsonFileStore;
use App\Tests\Support\DatabaseTrait;
use App\Tests\Support\FakeHttpHandler;
use App\Tests\Support\FakeWhatsAppGateway;
use GuzzleHttp\Psr7\Response;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class AlertTest extends WebTestCase
{
    use DatabaseTrait;

    private const SITE_URL = 'https://site.acme.test/status?token=query-secret-123';
    private const BOT_TOKEN = '123456:telegram-bot-secret';
    private const TELEGRAM_URL = 'https://api.telegram.org/bot' . self::BOT_TOKEN . '/sendMessage';
    private const AI_URL = 'https://ai.acme.test/hook';
    private const AI_SECRET = 'ai-hmac-secret-xyz';
    private const WA_KEY = 'whatsapp-api-key-abc';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->resetDatabase();
        $fs = new Filesystem();
        $fs->remove(static::getContainer()->get(JsonFileStore::class)->dir());
        $fs->remove(static::getContainer()->getParameter('kernel.project_dir') . '/var/monitor/ratelimit');
        FakeHttpHandler::reset();
        FakeWhatsAppGateway::reset();

        $box = static::getContainer()->get(SecretBox::class);
        $acme = $this->createCompany('Acme', 'acme');
        $this->saveConfig(
            (new AlertPolicy($acme))->setNotifyRecovery(true),
            (new Monitor($acme))->setCode('site')->setName('Site Acme')->setUrl(self::SITE_URL)->setMinInterval(60),
            (new Channel($acme))->setCode('mail')->setType('email')->setRecipients(['ops@acme.test']),
            (new Channel($acme))->setCode('tg')->setType('telegram')->setRecipients(['-100123456'])->setBotTokenEncrypted($box->encrypt(self::BOT_TOKEN)),
            (new Channel($acme))->setCode('wa')->setType('whatsapp')->setRecipients(['5511900000001'])->setProvider('unofficial')
                ->setServerUrl('https://wa.acme.test')->setOriginNumber('5511900000002')->setApiKeyEncrypted($box->encrypt(self::WA_KEY)),
            (new AiProvider($acme))->setCode('investigator')->setWebhookUrl(self::AI_URL)->setSecretEncrypted($box->encrypt(self::AI_SECRET)),
        );

        FakeHttpHandler::$routes[self::SITE_URL] = 'down';
        FakeHttpHandler::$routes[self::TELEGRAM_URL] = FakeHttpHandler::json(['ok' => true]);
        FakeHttpHandler::$routes[self::AI_URL] = new Response(202);
    }

    public function testDownAlertsEveryChannelAndTheAiOnceThenRecovery(): void
    {
        self::assertSame(0, $this->runMonitor()['alerts']['sent'], 'one failure is not a confirmed DOWN');

        $this->makeDue();
        $summary = $this->runMonitor();
        self::assertSame(['acme/site unknown->down'], $summary['transitions']);
        self::assertSame(4, $summary['alerts']['sent']);
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailHeaderSame($email, 'Subject', '[test] FORA DO AR: Site Acme');
        self::assertEmailTextBodyContains($email, 'Incidente: acme/site');

        self::assertCount(1, $this->requestsTo(self::TELEGRAM_URL));
        self::assertCount(1, FakeWhatsAppGateway::$sent);
        self::assertSame('5511900000001', FakeWhatsAppGateway::$sent[0]['destination']);

        $ai = $this->requestsTo(self::AI_URL);
        self::assertCount(1, $ai);
        $headers = $ai[0]['headers'];
        self::assertSame('sha256=' . AiWebhookNotifier::sign($headers['X-Monitor-Timestamp'][0], $ai[0]['body'], self::AI_SECRET), $headers['X-Monitor-Signature'][0]);
        $payload = json_decode($ai[0]['body'], true);
        self::assertSame('service.down', $payload['event']);
        self::assertSame('acme/site', $payload['incident']);
        self::assertSame('https://site.acme.test/status', $payload['service']['url']);
        self::assertSame('connection failed', $payload['last_result']['error']);
        self::assertCount(2, $payload['history']);

        // No secret anywhere: payloads, messages, state files, run summary.
        $everything = json_encode(array_filter(FakeHttpHandler::$requests, static fn ($r) => self::SITE_URL !== $r['url'])) . json_encode(FakeWhatsAppGateway::$sent) . $email->toString()
            . $this->client->getResponse()->getContent() . $this->allFiles(static::getContainer()->get(JsonFileStore::class)->dir());
        self::assertStringNotContainsString(self::AI_SECRET, $everything);
        self::assertStringNotContainsString('query-secret-123', $everything);
        self::assertSame(1, substr_count($everything, self::BOT_TOKEN), 'bot token only in the Telegram API URL itself');

        // Next run while still down: no new alert.
        $this->makeDue();
        self::assertSame(0, $this->runMonitor()['alerts']['sent']);

        // Recovery: channels only, never the AI.
        $this->makeDue();
        FakeHttpHandler::$routes[self::SITE_URL] = new Response(200);
        $summary = $this->runMonitor();
        self::assertSame(['acme/site down->up'], $summary['transitions']);
        self::assertSame(3, $summary['alerts']['sent']);
        self::assertCount(1, $this->requestsTo(self::AI_URL));

        $alerts = static::getContainer()->get(StateStore::class)->forClient('acme')['site']['alerts'];
        self::assertCount(7, $alerts);

        $acme = $this->em()->getRepository(Company::class)->findOneBy(['slug' => 'acme']);
        $this->client->loginUser($this->createUser('bob@acme.test', User::ROLE_USER, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/services/site', $acme->getId()));
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('td', 'ai:investigator');
    }

    public function testFlappingServiceIsRateLimited(): void
    {
        $this->goDown();
        self::assertSame(4, $this->lastSummary()['alerts']['sent']);

        $this->makeDue();
        FakeHttpHandler::$routes[self::SITE_URL] = new Response(200);
        self::assertSame(3, $this->runMonitor()['alerts']['sent']);

        FakeHttpHandler::$routes[self::SITE_URL] = 'down';
        $this->goDown();
        $alerts = $this->lastSummary()['alerts'];
        self::assertSame(0, $alerts['sent']);
        self::assertSame(4, $alerts['suppressed']);
        self::assertSame('rate_limited', static::getContainer()->get(StateStore::class)->forClient('acme')['site']['alerts'][0]['result']);
    }

    public function testBrokenChannelOpensCircuitWithoutBlockingTheOthers(): void
    {
        FakeHttpHandler::$routes[self::TELEGRAM_URL] = 'down';
        $circuits = static::getContainer()->get(CircuitBreaker::class);
        $circuits->failure('acme|channel:tg');
        $circuits->failure('acme|channel:tg');

        $this->goDown();
        $alerts = $this->lastSummary()['alerts'];
        self::assertSame(3, $alerts['sent']);
        self::assertSame(1, $alerts['failed']);
        self::assertTrue($circuits->isOpen('acme|channel:tg'));
        $tg = array_values(array_filter(static::getContainer()->get(StateStore::class)->forClient('acme')['site']['alerts'], static fn ($a) => 'channel:tg' === $a['to']));
        self::assertSame(['failed', 'connection failed'], [$tg[0]['result'], $tg[0]['error']]);

        // While open, the channel is not even called.
        $before = count($this->requestsTo(self::TELEGRAM_URL));
        $this->makeDue();
        FakeHttpHandler::$routes[self::SITE_URL] = new Response(200);
        $this->runMonitor();
        self::assertCount($before, $this->requestsTo(self::TELEGRAM_URL));
        self::assertSame('circuit_open', array_values(array_filter(static::getContainer()->get(StateStore::class)->forClient('acme')['site']['alerts'], static fn ($a) => 'channel:tg' === $a['to']))[0]['result']);
    }

    public function testWhatDoesNotFitTheTimeBudgetIsQueuedAndSentLater(): void
    {
        $dispatcher = static::getContainer()->get(AlertDispatcher::class);
        $clients = static::getContainer()->get(ClientCatalog::class)->all();
        $transition = ['client' => 'acme', 'id' => 'site', 'from' => 'unknown', 'to' => 'down', 'state' => ['target' => ['name' => 'Site Acme', 'url' => self::SITE_URL], 'status' => 'down', 'history' => []]];

        $first = $dispatcher([$transition], $clients, microtime(true) + 1);
        self::assertSame(['sent' => 0, 'failed' => 0, 'suppressed' => 0, 'expired' => 0, 'queued' => 1], $first['alerts']);

        $second = $dispatcher([], $clients, microtime(true) + 60);
        self::assertSame(4, $second['alerts']['sent']);
        self::assertSame(0, $second['alerts']['queued']);

        self::assertSame(0, $dispatcher([], $clients, microtime(true) + 60)['alerts']['sent'], 'nothing is sent twice');
    }

    private function goDown(): void
    {
        $this->makeDue();
        $this->runMonitor();
        $this->makeDue();
        $this->runMonitor();
    }

    /** @return array<string, mixed> */
    private function runMonitor(): array
    {
        $this->client->request('GET', '/monitor/run', server: ['HTTP_AUTHORIZATION' => 'Bearer test-token']);
        self::assertResponseIsSuccessful();

        return $this->lastSummary();
    }

    /** @return array<string, mixed> */
    private function lastSummary(): array
    {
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

    /** @return list<array<string, mixed>> */
    private function requestsTo(string $url): array
    {
        return array_values(array_filter(FakeHttpHandler::$requests, static fn ($r) => $r['url'] === $url));
    }

    private function allFiles(string $dir): string
    {
        $out = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $out .= file_get_contents((string) $file);
        }

        return $out;
    }
}
