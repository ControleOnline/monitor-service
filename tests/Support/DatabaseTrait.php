<?php

namespace App\Tests\Support;

use App\Entity\Company;
use App\Entity\User;
use App\Setup\AdminInstaller;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Recreates the SQLite test database from zero with the real migrations before each test.
 */
trait DatabaseTrait
{
    protected function resetDatabase(): void
    {
        $container = static::getContainer();
        $connection = $container->get('doctrine.dbal.default_connection');
        $schemaManager = $connection->createSchemaManager();
        $connection->executeStatement('PRAGMA foreign_keys = OFF');
        foreach ($schemaManager->listTableNames() as $table) {
            $connection->executeStatement('DROP TABLE ' . $connection->quoteSingleIdentifier($table));
        }
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        $container->get(AdminInstaller::class)->migrate();
    }

    protected function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    protected function createCompany(string $name, string $slug): Company
    {
        $company = new Company($name, $slug);
        $this->em()->persist($company);
        $this->em()->flush();

        return $company;
    }

    protected function createUser(string $email, string $role, ?Company $company, string $password = 'correct-horse-battery'): User
    {
        $user = (new User())->setEmail($email)->setName(ucfirst(strtok($email, '@')))->setRole($role)->setCompany($company);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, $password));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }
}
