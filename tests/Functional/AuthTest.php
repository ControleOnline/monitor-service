<?php

namespace App\Tests\Functional;

use App\Entity\User;
use App\Tests\Support\DatabaseTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AuthTest extends WebTestCase
{
    use DatabaseTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->resetDatabase();
    }

    public function testMigrationsCreateTablesFromZero(): void
    {
        $tables = $this->em()->getConnection()->createSchemaManager()->listTableNames();

        self::assertContains('monitor_companies', $tables);
        self::assertContains('monitor_users', $tables);
    }

    public function testAdminRequiresLogin(): void
    {
        $this->client->request('GET', '/admin');

        self::assertResponseRedirects('/login');
    }

    public function testLoginAndLogout(): void
    {
        $company = $this->createCompany('Acme', 'acme');
        $this->createUser('ana@acme.test', User::ROLE_USER, $company);

        $this->login('ana@acme.test', 'correct-horse-battery');
        self::assertResponseRedirects('/admin');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Olá, Ana');

        $this->client->submitForm('Sair');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');
    }

    public function testAnonymousAdminGoesToLoginAndComesBackToAdmin(): void
    {
        $company = $this->createCompany('Acme', 'acme');
        $this->createUser('ana@acme.test', User::ROLE_USER, $company);

        // "/" is the API documentation, not the panel: no redirect.
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');
        $this->login('ana@acme.test', 'correct-horse-battery');

        // Target path saved by the firewall when /admin was refused.
        self::assertResponseRedirects('http://localhost/admin');
    }

    public function testPasswordIsHashed(): void
    {
        $user = $this->createUser('root@co.test', User::ROLE_SUPER_ADMIN, null);

        self::assertNotSame('correct-horse-battery', $user->getPassword());
        self::assertTrue(password_verify('correct-horse-battery', $user->getPassword()));
    }

    public function testWrongPasswordIsRejectedAndThrottled(): void
    {
        $company = $this->createCompany('Acme', 'acme');
        $email = 'throttle-' . bin2hex(random_bytes(3)) . '@acme.test';
        $this->createUser($email, User::ROLE_USER, $company);

        for ($i = 0; $i < 5; ++$i) {
            $this->login($email, 'wrong-password');
            $this->client->followRedirect();
            self::assertSelectorExists('.flash.error');
        }

        // Even the right password is refused while throttled.
        $this->login($email, 'correct-horse-battery');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash.error', 'tentativas');
    }

    public function testLoginWithoutCsrfIsRejected(): void
    {
        $company = $this->createCompany('Acme', 'acme');
        $this->createUser('ana@acme.test', User::ROLE_USER, $company);

        $this->client->request('POST', '/login', ['email' => 'ana@acme.test', 'password' => 'correct-horse-battery']);
        $this->client->followRedirect();

        self::assertSelectorExists('.flash.error');
        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/login');
    }

    public function testDisabledCompanyCannotLogin(): void
    {
        $company = $this->createCompany('Acme', 'acme');
        $this->createUser('ana@acme.test', User::ROLE_USER, $company);
        $company->setActive(false);
        $this->em()->flush();

        $this->login('ana@acme.test', 'correct-horse-battery');
        $this->client->followRedirect();

        self::assertSelectorTextContains('.flash.error', 'Empresa desativada');
    }

    public function testWebSetupNeedsNoTokenAndCreatesFirstSuperAdminOnce(): void
    {
        $crawler = $this->client->request('GET', '/setup');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="setup_token"]');

        $form = $crawler->selectButton('Instalar')->form(['email' => 'root@co.test', 'name' => 'Root', 'password' => 'a-very-long-password']);
        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        self::assertAnySelectorTextContains('.flash.success', 'Super-admin criado');
        self::assertCount(1, $this->em()->getRepository(User::class)->findBy(['role' => User::ROLE_SUPER_ADMIN]));

        // With a super-admin in place, anonymous visitors are sent to the login page.
        $this->client->request('GET', '/setup');
        self::assertResponseRedirects('/login');
        $this->client->request('POST', '/setup', ['email' => 'other@co.test', 'name' => 'Other', 'password' => 'a-very-long-password']);
        self::assertResponseRedirects('/login');
        self::assertCount(1, $this->em()->getRepository(User::class)->findBy(['role' => User::ROLE_SUPER_ADMIN]));
    }

    public function testSetupRejectsPostWithoutCsrfToken(): void
    {
        $this->client->request('POST', '/setup', ['email' => 'root@co.test', 'name' => 'Root', 'password' => 'a-very-long-password']);

        self::assertResponseStatusCodeSame(400);
        self::assertCount(0, $this->em()->getRepository(User::class)->findBy(['role' => User::ROLE_SUPER_ADMIN]));
    }

    private function login(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->selectButton('Entrar')->form(['email' => $email, 'password' => $password]);
        $this->client->submit($form);
    }
}
