<?php

namespace App\Tests\Functional;

use App\Entity\AiProvider;
use App\Entity\AlertPolicy;
use App\Entity\Channel;
use App\Entity\Monitor;
use App\Entity\User;
use App\Monitor\Storage\JsonFileStore;
use App\Security\SecretBox;
use App\Tests\Support\DatabaseTrait;
use App\Tests\Support\FakeHttpHandler;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ClientSettingsTest extends WebTestCase
{
    use DatabaseTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->resetDatabase();
        (new Filesystem())->remove(static::getContainer()->get(JsonFileStore::class)->dir());
        FakeHttpHandler::reset();
    }

    public function testCompanyAdminManagesEverythingInTheDatabaseAndNextRunUsesIt(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));
        $base = sprintf('/admin/company/%d', $acme->getId());

        $this->client->request('GET', $base . '/monitors/new');
        $this->client->submitForm('Salvar', [
            'monitor[code]' => 'site', 'monitor[name]' => 'Site', 'monitor[url]' => 'https://site.acme.test/',
            'monitor[method]' => 'GET', 'monitor[timeout]' => 5, 'monitor[expectedStatus]' => '200, 301',
            'monitor[minInterval]' => 60, 'monitor[source]' => 'manual', 'monitor[enabled]' => true,
        ]);
        self::assertResponseRedirects($base . '/settings');

        $this->client->request('GET', $base . '/ais/new');
        $this->client->submitForm('Salvar', [
            'ai_provider[code]' => 'claude', 'ai_provider[name]' => 'Investigador',
            'ai_provider[webhookUrl]' => 'https://ai.acme.test/hook', 'ai_provider[secret]' => 'super-secret-hmac-key',
            'ai_provider[enabled]' => true,
        ]);
        self::assertResponseRedirects($base . '/settings');

        $this->client->request('GET', $base . '/channels/new');
        $this->client->submitForm('Salvar', [
            'channel[code]' => 'ops-tg', 'channel[type]' => 'telegram', 'channel[recipients]' => "-100123456\n@acme_ops",
            'channel[botToken]' => '123456:telegram-bot-token', 'channel[enabled]' => true,
        ]);
        self::assertResponseRedirects($base . '/settings');

        $this->client->request('GET', $base . '/settings');
        $this->client->submitForm('Salvar política', [
            'alert_policy[confirmFailures]' => 3, 'alert_policy[notifyRecovery]' => false, 'alert_policy[minSecondsBetweenAlerts]' => 600,
        ]);
        self::assertResponseRedirects($base . '/settings');

        // Stored in the database; secrets only as enc:v1: values.
        $connection = $this->em()->getConnection();
        $dump = json_encode([
            $connection->fetchAllAssociative('SELECT * FROM ai_providers'),
            $connection->fetchAllAssociative('SELECT * FROM channels'),
        ]);
        self::assertStringNotContainsString('super-secret-hmac-key', $dump);
        self::assertStringNotContainsString('telegram-bot-token', $dump);
        $this->em()->clear();
        $box = static::getContainer()->get(SecretBox::class);
        $ai = $this->em()->getRepository(AiProvider::class)->findOneBy(['code' => 'claude']);
        self::assertStringStartsWith('enc:v1:', $ai->getSecretEncrypted());
        self::assertSame('super-secret-hmac-key', $box->reveal($ai->getSecretEncrypted()));
        $channel = $this->em()->getRepository(Channel::class)->findOneBy(['code' => 'ops-tg']);
        self::assertSame(['-100123456', '@acme_ops'], $channel->getRecipients());
        self::assertSame('123456:telegram-bot-token', $box->reveal($channel->getBotTokenEncrypted()));
        self::assertSame([200, 301], $this->em()->getRepository(Monitor::class)->findOneBy(['code' => 'site'])->getExpectedStatus());
        $policy = $this->em()->getRepository(AlertPolicy::class)->findOneBy([]);
        self::assertSame([3, false, 600], [$policy->getConfirmFailures(), $policy->isNotifyRecovery(), $policy->getMinSecondsBetweenAlerts()]);

        // Editing without a new secret keeps the stored one; the page never shows it.
        $crawler = $this->client->request('GET', $base . '/ais/claude/edit');
        self::assertSame('', $crawler->filter('input[name="ai_provider[secret]"]')->attr('value') ?? '');
        self::assertStringNotContainsString('enc:v1:', (string) $this->client->getResponse()->getContent());
        $this->client->submitForm('Salvar', ['ai_provider[name]' => 'Novo nome']);
        self::assertResponseRedirects($base . '/settings');
        $this->em()->clear();
        $ai = $this->em()->getRepository(AiProvider::class)->findOneBy(['code' => 'claude']);
        self::assertSame('Novo nome', $ai->getName());
        self::assertSame('super-secret-hmac-key', $box->reveal($ai->getSecretEncrypted()));

        $this->client->request('GET', $base . '/settings');
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('enc:v1:', $page);
        self::assertStringNotContainsString('super-secret-hmac-key', $page);

        // The next /monitor/run reads the new configuration (the admin dropped the cached catalog).
        FakeHttpHandler::$routes['https://site.acme.test/'] = new \GuzzleHttp\Psr7\Response(301);
        $this->client->request('GET', '/monitor/run?token=test-token');
        $summary = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(1, $summary['clients']);
        self::assertSame(1, $summary['checked']);
        self::assertSame(0, $summary['failed'], '301 is an expected status');
        self::assertSame([], $summary['configErrors']);
    }

    public function testInvalidChannelIsRejectedWithClearMessage(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('GET', sprintf('/admin/company/%d/channels/new', $acme->getId()));
        $this->client->submitForm('Salvar', ['channel[code]' => 'mail', 'channel[type]' => 'email', 'channel[recipients]' => 'not-an-email']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('ul.errors', 'Destinatário inválido');

        // Telegram without a bot token.
        $this->client->submitForm('Salvar', ['channel[code]' => 'tg', 'channel[type]' => 'telegram', 'channel[recipients]' => '-100123456']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('ul.errors', 'token do bot');
        self::assertSame(0, $this->em()->getRepository(Channel::class)->count([]));
    }

    public function testDuplicateCodeIsRejected(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->saveConfig((new Monitor($acme))->setCode('site')->setUrl('https://site.acme.test/'));
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('GET', sprintf('/admin/company/%d/monitors/new', $acme->getId()));
        $this->client->submitForm('Salvar', ['monitor[code]' => 'site', 'monitor[url]' => 'https://other.acme.test/']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('ul.errors', 'Já existe um item com esse identificador.');
    }

    public function testOtherCompanyAndPlainUserAreDenied(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $globex = $this->createCompany('Globex', 'globex');
        $this->saveConfig((new Monitor($globex))->setCode('site')->setUrl('https://globex.test/'));

        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));
        foreach (['/settings', '/users', '/monitors/site/edit', '/monitors/new'] as $path) {
            $this->client->request('GET', sprintf('/admin/company/%d%s', $globex->getId(), $path));
            self::assertResponseStatusCodeSame(403, $path);
        }
        // Items are looked up inside the company of the URL: another company's code is not found.
        $this->client->request('GET', sprintf('/admin/company/%d/monitors/site/edit', $acme->getId()));
        self::assertResponseStatusCodeSame(404);

        $this->client->loginUser($this->createUser('bob@acme.test', User::ROLE_USER, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/settings', $acme->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testDeleteRequiresCsrf(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->saveConfig((new Channel($acme))->setCode('mail')->setType('email')->setRecipients(['ops@acme.test']));
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('POST', sprintf('/admin/company/%d/channels/mail/delete', $acme->getId()), ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', sprintf('/admin/company/%d/settings', $acme->getId()));
        $this->client->submitForm('Remover');
        self::assertSame(0, $this->em()->getRepository(Channel::class)->count([]));
    }

    public function testCompanyUsersScreen(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $globex = $this->createCompany('Globex', 'globex');
        $this->createUser('gus@globex.test', User::ROLE_USER, $globex);
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('GET', sprintf('/admin/company/%d/users', $acme->getId()));
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('td', 'ana@acme.test');
        self::assertAnySelectorTextNotContains('td', 'gus@globex.test');

        // The super-admin role is not even offered.
        $crawler = $this->client->request('GET', sprintf('/admin/company/%d/users/new', $acme->getId()));
        self::assertCount(0, $crawler->filter('option[value="super_admin"]'));
        self::assertCount(0, $crawler->filter('select[name="user[company]"]'));

        $this->client->submitForm('Salvar', [
            'user[name]' => 'Carla', 'user[email]' => 'carla@acme.test', 'user[role]' => User::ROLE_COMPANY_ADMIN,
            'user[plainPassword]' => 'correct-horse-battery', 'user[active]' => true,
        ]);
        self::assertResponseRedirects(sprintf('/admin/company/%d/users', $acme->getId()));
        $carla = $this->em()->getRepository(User::class)->findOneBy(['email' => 'carla@acme.test']);
        self::assertTrue($carla->belongsTo($acme));
        self::assertTrue($carla->isCompanyAdmin());

        // A forged super-admin role is rejected.
        $this->client->request('POST', sprintf('/admin/company/%d/users/new', $acme->getId()), ['user' => [
            'name' => 'Evil', 'email' => 'evil@acme.test', 'role' => User::ROLE_SUPER_ADMIN, 'plainPassword' => 'correct-horse-battery',
        ]]);
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => 'evil@acme.test']));
    }
}
