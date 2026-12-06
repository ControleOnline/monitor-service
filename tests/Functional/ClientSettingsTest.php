<?php

namespace App\Tests\Functional;

use App\ClientConfig\ClientConfigStore;
use App\ClientConfig\SecretBox;
use App\Entity\User;
use App\Tests\Support\DatabaseTrait;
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
        $this->resetDatabase();
        (new Filesystem())->remove(static::getContainer()->get(ClientConfigStore::class)->dir());
    }

    public function testCompanyAdminEditsAisAndChannelsAndNextRunUsesThem(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('GET', sprintf('/admin/company/%d/ais/new', $acme->getId()));
        $this->client->submitForm('Salvar', [
            'ai_webhook[id]' => 'claude', 'ai_webhook[name]' => 'Investigador',
            'ai_webhook[webhook_url]' => 'https://ai.acme.test/hook', 'ai_webhook[secret]' => 'super-secret-hmac-key',
            'ai_webhook[enabled]' => true,
        ]);
        self::assertResponseRedirects(sprintf('/admin/company/%d/settings', $acme->getId()));

        $this->client->request('GET', sprintf('/admin/company/%d/channels/new', $acme->getId()));
        $this->client->submitForm('Salvar', [
            'channel[id]' => 'ops-tg', 'channel[type]' => 'telegram', 'channel[recipients]' => "-100123456\n@acme_ops",
            'channel[bot_token]' => '123456:telegram-bot-token', 'channel[enabled]' => true,
        ]);
        self::assertResponseRedirects();

        $store = static::getContainer()->get(ClientConfigStore::class);
        $file = (string) file_get_contents($store->dir() . '/acme.yaml');
        self::assertStringNotContainsString('super-secret-hmac-key', $file);
        self::assertStringNotContainsString('telegram-bot-token', $file);

        $config = (new ClientConfigStore($store->dir()))->load('acme');
        self::assertSame('https://ai.acme.test/hook', $config['ais'][0]['webhook_url']);
        self::assertSame(['-100123456', '@acme_ops'], $config['channels'][0]['recipients']);
        $box = static::getContainer()->get(SecretBox::class);
        self::assertSame('super-secret-hmac-key', $box->reveal($config['ais'][0]['secret']));

        // Editing without a new secret keeps the stored one; the page never shows it.
        $crawler = $this->client->request('GET', sprintf('/admin/company/%d/ais/claude/edit', $acme->getId()));
        self::assertSame('', $crawler->filter('input[name="ai_webhook[secret]"]')->attr('value') ?? '');
        $this->client->submitForm('Salvar', ['ai_webhook[name]' => 'Novo nome']);
        $config = (new ClientConfigStore($store->dir()))->load('acme');
        self::assertSame('Novo nome', $config['ais'][0]['name']);
        self::assertSame('super-secret-hmac-key', $box->reveal($config['ais'][0]['secret']));

        // The next /monitor/run reads the new file.
        $this->client->request('GET', '/monitor/run?token=test-token');
        $summary = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(1, $summary['clients']);
        self::assertSame([], $summary['configErrors']);
    }

    public function testInvalidChannelIsRejectedWithClearMessage(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('GET', sprintf('/admin/company/%d/channels/new', $acme->getId()));
        $this->client->submitForm('Salvar', ['channel[id]' => 'mail', 'channel[type]' => 'email', 'channel[recipients]' => 'not-an-email']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('ul.errors', 'Invalid email recipient');
    }

    public function testOtherCompanyAndPlainUserAreDenied(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $globex = $this->createCompany('Globex', 'globex');
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/settings', $globex->getId()));
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->createUser('bob@acme.test', User::ROLE_USER, $acme));
        $this->client->request('GET', sprintf('/admin/company/%d/settings', $acme->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testDeleteRequiresCsrf(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $store = static::getContainer()->get(ClientConfigStore::class);
        $config = $store->blank('acme');
        $config['channels'][] = ['id' => 'mail', 'type' => 'email', 'recipients' => ['ops@acme.test']];
        $store->save('acme', $config);
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));

        $this->client->request('POST', sprintf('/admin/company/%d/channels/mail/delete', $acme->getId()), ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', sprintf('/admin/company/%d/settings', $acme->getId()));
        $this->client->submitForm('Remover');
        self::assertSame([], (new ClientConfigStore($store->dir()))->load('acme')['channels']);
    }
}
