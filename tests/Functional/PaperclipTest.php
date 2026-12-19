<?php

namespace App\Tests\Functional;

use App\Entity\AlertPolicy;
use App\Entity\Monitor;
use App\Entity\PaperclipSettings;
use App\Entity\User;
use App\Monitor\Storage\JsonFileStore;
use App\Security\SecretBox;
use App\Tests\Support\DatabaseTrait;
use App\Tests\Support\FakeHttpHandler;
use GuzzleHttp\Psr7\Response;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;

final class PaperclipTest extends WebTestCase
{
    use DatabaseTrait;

    private const SITE_URL = 'https://site.acme.test/health-page';
    private const BASE = 'https://paperclip.test';
    private const KEY = 'pcp_board_secret_key_123';
    private const ISSUES_URL = self::BASE . '/api/companies/co-1/issues';
    private const COMMENTS_URL = self::BASE . '/api/issues/iss-1/comments';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->resetDatabase();
        (new Filesystem())->remove(static::getContainer()->get(JsonFileStore::class)->dir());
        FakeHttpHandler::reset();

        $acme = $this->createCompany('Acme', 'acme');
        $this->saveConfig(
            new AlertPolicy($acme),
            (new Monitor($acme))->setCode('site')->setName('Site Acme')->setUrl(self::SITE_URL)->setMinInterval(60),
        );
        FakeHttpHandler::$routes[self::SITE_URL] = 'down';
        FakeHttpHandler::$routes[self::ISSUES_URL] = FakeHttpHandler::json(['id' => 'iss-1', 'identifier' => 'CO-42'], 201);
        FakeHttpHandler::$routes[self::COMMENTS_URL] = FakeHttpHandler::json(['id' => 'c-1'], 201);
        FakeHttpHandler::$routes[self::BASE . '/api/companies?scope=accessible'] = FakeHttpHandler::json([['id' => 'co-1', 'name' => 'Controle Online'], ['id' => 'co-2', 'name' => 'Outra']]);
        FakeHttpHandler::$routes[self::BASE . '/api/companies/co-1/agents'] = FakeHttpHandler::json([
            ['id' => 'ag-1', 'name' => 'SysAdmin', 'title' => 'Infraestrutura', 'status' => 'idle'],
            ['id' => 'ag-9', 'name' => 'Antigo', 'status' => 'terminated'],
        ]);
    }

    public function testOneIssuePerIncidentAssignedToTheAgent(): void
    {
        $this->configure();
        $this->downConfirmed();

        $issues = $this->requestsTo(self::ISSUES_URL);
        self::assertCount(1, $issues);
        self::assertSame('Bearer ' . self::KEY, $issues[0]['headers']['Authorization'][0]);
        $body = json_decode($issues[0]['body'], true);
        self::assertSame('todo', $body['status']);
        self::assertSame('ag-1', $body['assigneeAgentId']);
        self::assertSame('[C3PO] Fora do ar: Site Acme (Acme)', $body['title']);
        self::assertStringContainsString(self::SITE_URL, $body['description']);
        self::assertStringContainsString('a cada 1 min', $body['description']);
        self::assertStringContainsString('Fora do ar desde', $body['description']);
        self::assertNotEmpty($body['idempotencyKey']);

        // Still DOWN on the next checks: no second issue.
        $this->makeDue();
        $this->runMonitor();
        $this->makeDue();
        $this->runMonitor();
        self::assertCount(1, $this->requestsTo(self::ISSUES_URL));
        $incident = $this->incidents()['acme/site'];
        self::assertSame('iss-1', $incident['issue_id']);
        self::assertSame('CO-42', $incident['issue_identifier']);
    }

    public function testRecoveryCommentsOnTheIssueWithDurationOnce(): void
    {
        $this->configure();
        $this->downConfirmed();

        FakeHttpHandler::$routes[self::SITE_URL] = new Response(200);
        $this->makeDue();
        $summary = $this->runMonitor();
        self::assertSame(1, $summary['paperclip']['commented']);

        $comments = $this->requestsTo(self::COMMENTS_URL);
        self::assertCount(1, $comments);
        $body = json_decode($comments[0]['body'], true);
        self::assertStringContainsString('normalizou', $body['body']);
        self::assertStringContainsString('Ficou fora do ar por', $body['body']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $body['clientRequestId']);
        self::assertSame([], $this->incidents());

        $this->makeDue();
        $this->runMonitor();
        self::assertCount(1, $this->requestsTo(self::COMMENTS_URL));
        self::assertCount(1, $this->requestsTo(self::ISSUES_URL));
    }

    public function testPaperclipFailureIsRecordedAndRetriedWithoutDuplicates(): void
    {
        $this->configure();
        FakeHttpHandler::$routes[self::ISSUES_URL] = new Response(503);
        $this->downConfirmed();

        $incident = $this->incidents()['acme/site'];
        self::assertNull($incident['issue_id']);
        self::assertSame(1, $incident['attempts']);
        self::assertStringContainsString('HTTP 503', $incident['last_error']);
        self::assertStringNotContainsString(self::KEY, json_encode($this->incidents()));

        FakeHttpHandler::$routes[self::ISSUES_URL] = FakeHttpHandler::json(['id' => 'iss-1', 'identifier' => 'CO-42'], 201);
        $this->makeDue();
        $summary = $this->runMonitor();
        self::assertSame(1, $summary['paperclip']['created']);
        $issues = $this->requestsTo(self::ISSUES_URL);
        self::assertCount(2, $issues, 'one failed attempt, one retry');
        self::assertSame(json_decode($issues[0]['body'], true)['idempotencyKey'], json_decode($issues[1]['body'], true)['idempotencyKey']);
        self::assertSame('iss-1', $this->incidents()['acme/site']['issue_id']);
        self::assertNull($this->incidents()['acme/site']['last_error']);

        $this->makeDue();
        $this->runMonitor();
        self::assertCount(2, $this->requestsTo(self::ISSUES_URL));
    }

    public function testNothingIsSentWhileTheConnectionIsNotReady(): void
    {
        $this->configure(enabled: false);
        $this->downConfirmed();

        self::assertCount(0, $this->requestsTo(self::ISSUES_URL));
        self::assertSame([], $this->incidents());
    }

    public function testSettingsScreenIsForSuperAdminsAndNeverShowsTheKey(): void
    {
        $acme = $this->em()->getRepository(\App\Entity\Company::class)->findOneBy(['slug' => 'acme']);
        $this->client->loginUser($this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme));
        $this->client->request('GET', '/admin/settings');
        self::assertResponseStatusCodeSame(403);

        $this->client->loginUser($this->createUser('root@c3po.test', User::ROLE_SUPER_ADMIN, null));
        $this->client->request('GET', '/admin/settings');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Salvar', ['base_url' => self::BASE, 'api_key' => self::KEY]);
        $this->client->followRedirect();

        // Companies come from the API, by name; then the agents of the chosen company.
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString(self::KEY, $html);
        self::assertStringContainsString('>Controle Online</option>', $html);
        $this->client->submitForm('Salvar', ['company_id' => 'co-1']);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('>SysAdmin · Infraestrutura</option>', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Antigo', (string) $this->client->getResponse()->getContent());
        $form = $crawler->selectButton('Salvar')->form(['agent_id' => 'ag-1']);
        $form['enabled']->tick();
        $this->client->submit($form);
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Configuração salva');

        $settings = $this->em()->getRepository(PaperclipSettings::class)->findOneBy([]);
        $this->em()->refresh($settings);
        self::assertTrue($settings->isReady());
        self::assertSame('Controle Online', $settings->getCompanyName());
        self::assertSame('SysAdmin · Infraestrutura', $settings->getAgentName());
        self::assertStringStartsWith('enc:v1:', $settings->getApiKeyEncrypted());

        // An id that is not in the API list is ignored.
        $form = $this->client->getCrawler()->selectButton('Salvar')->form()->disableValidation();
        $form['agent_id']->setValue('ag-unknown');
        $this->client->submit($form);
        $this->client->followRedirect();
        $this->em()->clear();
        self::assertSame('ag-1', $this->em()->getRepository(PaperclipSettings::class)->findOneBy([])->getAgentId());
        $this->client->submitForm('Testar conexão');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.success', 'Conexão OK: 2 empresa(s)');
    }

    public function testEscalationOnceAndRecoveryClosesTheIssue(): void
    {
        $this->configure();
        FakeHttpHandler::$routes[self::BASE . '/api/issues/iss-1'] = FakeHttpHandler::json(['id' => 'iss-1', 'status' => 'done']);
        $this->downConfirmed();
        self::assertCount(1, $this->requestsTo(self::ISSUES_URL));

        // Simulate the deadline passing without resolution: one escalation, no spam.
        $store = static::getContainer()->get(JsonFileStore::class);
        $incidents = $this->incidents();
        $incidents['acme/site']['opened_at'] -= 7200;
        $store->write('paperclip', 'incidents', $incidents);

        $this->makeDue();
        $summary = $this->runMonitor();
        self::assertSame(1, $summary['paperclip']['escalated']);
        $comments = $this->requestsTo(self::COMMENTS_URL);
        self::assertCount(1, $comments);
        self::assertStringContainsString('Escalação do C3PO', json_decode($comments[0]['body'], true)['body']);

        $this->makeDue();
        $summary = $this->runMonitor();
        self::assertSame(0, $summary['paperclip']['escalated']);
        self::assertCount(1, $this->requestsTo(self::COMMENTS_URL));
        self::assertCount(1, $this->requestsTo(self::ISSUES_URL));

        // Recovery: report comment with the outage period, then the issue is closed.
        FakeHttpHandler::$routes[self::SITE_URL] = new Response(200);
        $this->makeDue();
        $summary = $this->runMonitor();
        self::assertSame(1, $summary['paperclip']['commented']);
        self::assertSame(1, $summary['paperclip']['closed']);
        $patches = array_values(array_filter(FakeHttpHandler::$requests, static fn ($r) => self::BASE . '/api/issues/iss-1' === $r['url'] && 'PATCH' === $r['method']));
        self::assertCount(1, $patches);
        self::assertSame('done', json_decode($patches[0]['body'], true)['status']);
        self::assertSame([], $this->incidents());
    }

    private function configure(bool $enabled = true): void
    {
        $settings = (new PaperclipSettings())->setBaseUrl(self::BASE)
            ->setApiKeyEncrypted(static::getContainer()->get(SecretBox::class)->encrypt(self::KEY))
            ->setCompany('co-1', 'Controle Online')->setAgent('ag-1', 'SysAdmin')->setEnabled($enabled);
        $this->em()->persist($settings);
        $this->em()->flush();
    }

    private function downConfirmed(): void
    {
        $this->runMonitor();
        $this->makeDue();
        $this->runMonitor();
    }

    /** @return array<string, mixed> */
    private function runMonitor(): array
    {
        $this->client->request('GET', '/monitor/run');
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

    /** @return array<string, array<string, mixed>> */
    private function incidents(): array
    {
        return static::getContainer()->get(JsonFileStore::class)->read('paperclip', 'incidents');
    }

    /** @return list<array<string, mixed>> */
    private function requestsTo(string $url): array
    {
        return array_values(array_filter(FakeHttpHandler::$requests, static fn ($r) => $r['url'] === $url && 'POST' === $r['method']));
    }
}
