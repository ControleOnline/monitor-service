<?php

namespace App\Tests\Functional;

use App\Entity\Company;
use App\Entity\User;
use App\Tests\Support\DatabaseTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AdminCrudTest extends WebTestCase
{
    use DatabaseTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testSuperAdminCreatesCompanyAndCompanyAdminWhoCreatesAUser(): void
    {
        $root = $this->createUser('root@co.test', User::ROLE_SUPER_ADMIN, null);
        $this->client->loginUser($root);

        // Super-admin creates the company.
        $this->client->request('GET', '/admin/companies/new');
        $this->client->submitForm('Salvar', ['company[name]' => 'Acme Ltda', 'company[slug]' => 'acme', 'company[active]' => true]);
        $acme = $this->em()->getRepository(Company::class)->findOneBy(['slug' => 'acme']);
        self::assertNotNull($acme);
        // Straight to the company settings, where its registration token is shown once.
        self::assertResponseRedirects(sprintf('/admin/company/%d/settings', $acme->getId()));
        self::assertTrue($acme->hasRegistrationToken());

        // ...and a company-admin of that company.
        $this->client->request('GET', '/admin/users/new');
        $this->client->submitForm('Salvar', [
            'user[name]' => 'Ana', 'user[email]' => 'ana@acme.test', 'user[role]' => User::ROLE_COMPANY_ADMIN,
            'user[company]' => (string) $acme->getId(), 'user[plainPassword]' => 'a-very-long-password', 'user[active]' => true,
        ]);
        self::assertResponseRedirects('/admin/users');

        // The company-admin logs in and creates a user of their own company.
        $this->client->request('GET', '/admin');
        $this->client->submitForm('Sair');
        $this->client->request('GET', '/login');
        $this->client->submitForm('Entrar', ['email' => 'ana@acme.test', 'password' => 'a-very-long-password']);
        self::assertResponseRedirects('/admin');

        $this->client->request('GET', '/admin/users/new');
        self::assertSelectorNotExists('select[name="user[company]"]');
        $this->client->submitForm('Salvar', [
            'user[name]' => 'Bruno', 'user[email]' => 'bruno@acme.test', 'user[role]' => User::ROLE_USER,
            'user[plainPassword]' => 'another-long-password',
        ]);
        self::assertResponseRedirects('/admin/users');

        $this->em()->clear();
        $bruno = $this->em()->getRepository(User::class)->findOneBy(['email' => 'bruno@acme.test']);
        self::assertSame('acme', $bruno->getCompany()->getSlug());
        self::assertSame(User::ROLE_USER, $bruno->getRole());
    }

    public function testCompanyAdminCannotSeeOrChangeAnotherCompany(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $globex = $this->createCompany('Globex', 'globex');
        $ana = $this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme);
        $gus = $this->createUser('gus@globex.test', User::ROLE_USER, $globex);
        $this->client->loginUser($ana);

        $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('td', 'ana@acme.test');
        self::assertAnySelectorTextNotContains('td', 'gus@globex.test');

        $this->client->request('GET', sprintf('/admin/users/%d/edit', $gus->getId()));
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', sprintf('/admin/users/%d/toggle', $gus->getId()), ['_token' => 'whatever']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/companies');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', sprintf('/admin/companies/%d/edit', $globex->getId()));
        self::assertResponseStatusCodeSame(403);
    }

    public function testCompanyAdminCannotEscalateToSuperAdminNorMoveUsers(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $ana = $this->createUser('ana@acme.test', User::ROLE_COMPANY_ADMIN, $acme);
        $this->client->loginUser($ana);

        $crawler = $this->client->request('GET', '/admin/users/new');
        $form = $crawler->selectButton('Salvar')->form();
        $values = $form->getPhpValues();
        $values['user']['name'] = 'Eve';
        $values['user']['email'] = 'eve@acme.test';
        $values['user']['role'] = User::ROLE_SUPER_ADMIN;
        $values['user']['plainPassword'] = 'a-very-long-password';
        $this->client->request('POST', '/admin/users/new', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em()->getRepository(User::class)->findOneBy(['email' => 'eve@acme.test']));
    }

    public function testPlainUserHasNoAccessToCruds(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->client->loginUser($this->createUser('bob@acme.test', User::ROLE_USER, $acme));

        foreach (['/admin/users', '/admin/users/new', '/admin/companies'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403, $url);
        }
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
    }

    public function testToggleRequiresCsrf(): void
    {
        $acme = $this->createCompany('Acme', 'acme');
        $this->client->loginUser($this->createUser('root@co.test', User::ROLE_SUPER_ADMIN, null));

        $this->client->request('POST', sprintf('/admin/companies/%d/toggle', $acme->getId()), ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/companies');
        $this->client->submitForm('Desativar');
        self::assertResponseRedirects('/admin/companies');
        $this->em()->clear();
        self::assertFalse($this->em()->find(Company::class, $acme->getId())->isActive());
    }

    public function testFormWithoutCsrfIsRejected(): void
    {
        $this->client->loginUser($this->createUser('root@co.test', User::ROLE_SUPER_ADMIN, null));
        $this->client->request('POST', '/admin/companies/new', ['company' => ['name' => 'X', 'slug' => 'x']]);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em()->getRepository(Company::class)->findOneBy(['slug' => 'x']));
    }

    public function testListSearchAndPagination(): void
    {
        for ($i = 1; $i <= 25; ++$i) {
            $this->createCompany(sprintf('Empresa %02d', $i), sprintf('empresa-%02d', $i));
        }
        $this->client->loginUser($this->createUser('root@co.test', User::ROLE_SUPER_ADMIN, null));

        $crawler = $this->client->request('GET', '/admin/companies');
        self::assertCount(20, $crawler->filter('tbody tr'));
        self::assertSelectorTextContains('.pagination', 'Página 1 de 2');

        $crawler = $this->client->request('GET', '/admin/companies?q=empresa-07');
        self::assertCount(1, $crawler->filter('tbody tr'));

        $this->client->request('GET', '/admin/companies?q=nada');
        self::assertSelectorTextContains('.empty', 'Nenhuma empresa encontrada');
    }
}
