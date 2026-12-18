<?php

namespace App\Setup;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\MigratorConfiguration;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Shared by the CLI command and the one-time web setup (the hosting may have no SSH).
 */
final class AdminInstaller
{
    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private readonly DependencyFactory $migrations,
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly ValidatorInterface $validator,
    ) {
    }

    /** @return int number of migrations executed */
    public function migrate(): int
    {
        $this->migrations->getMetadataStorage()->ensureInitialized();
        $version = $this->migrations->getVersionAliasResolver()->resolveVersionAlias('latest');
        $plan = $this->migrations->getMigrationPlanCalculator()->getPlanUntilVersion($version);
        if (0 === count($plan)) {
            return 0;
        }
        $this->migrations->getMigrator()->migrate($plan, (new MigratorConfiguration())->setAllOrNothing(false));

        return count($plan);
    }

    public function hasSuperAdmin(): bool
    {
        return $this->users->hasSuperAdmin();
    }

    /**
     * @return list<string> validation errors (empty on success)
     */
    public function createSuperAdmin(string $email, string $name, string $plainPassword): array
    {
        if (strlen($plainPassword) < 12) {
            return ['A senha precisa de pelo menos 12 caracteres.'];
        }
        $user = (new User())->setEmail($email)->setName($name)->setRole(User::ROLE_SUPER_ADMIN);
        $user->setPassword($this->hasher->hashPassword($user, $plainPassword));

        $errors = [];
        foreach ($this->validator->validate($user) as $violation) {
            $errors[] = $violation->getPropertyPath() . ': ' . $violation->getMessage();
        }
        if ($errors) {
            return $errors;
        }
        $this->em->persist($user);
        $this->em->flush();

        return [];
    }
}
