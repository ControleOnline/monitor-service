<?php

namespace App\Tests\Unit;

use App\Entity\Company;
use App\Entity\User;
use App\Security\Voter\CompanyVoter;
use App\Security\Voter\UserVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

final class VotersTest extends TestCase
{
    private Company $acme;
    private Company $globex;

    protected function setUp(): void
    {
        $this->acme = $this->company(1, 'acme');
        $this->globex = $this->company(2, 'globex');
    }

    /** @return iterable<string, array{string, string, string, int}> */
    public static function companyMatrix(): iterable
    {
        $g = VoterInterface::ACCESS_GRANTED;
        $d = VoterInterface::ACCESS_DENIED;
        // role, attribute, target company (own|other), expected
        yield 'super views other' => [User::ROLE_SUPER_ADMIN, CompanyVoter::VIEW, 'other', $g];
        yield 'super manages other' => [User::ROLE_SUPER_ADMIN, CompanyVoter::MANAGE, 'other', $g];
        yield 'super administers' => [User::ROLE_SUPER_ADMIN, CompanyVoter::ADMINISTER, 'other', $g];
        yield 'company admin views own' => [User::ROLE_COMPANY_ADMIN, CompanyVoter::VIEW, 'own', $g];
        yield 'company admin manages own' => [User::ROLE_COMPANY_ADMIN, CompanyVoter::MANAGE, 'own', $g];
        yield 'company admin cannot administer' => [User::ROLE_COMPANY_ADMIN, CompanyVoter::ADMINISTER, 'own', $d];
        yield 'company admin cannot view other' => [User::ROLE_COMPANY_ADMIN, CompanyVoter::VIEW, 'other', $d];
        yield 'company admin cannot manage other' => [User::ROLE_COMPANY_ADMIN, CompanyVoter::MANAGE, 'other', $d];
        yield 'user views own' => [User::ROLE_USER, CompanyVoter::VIEW, 'own', $g];
        yield 'user cannot manage own' => [User::ROLE_USER, CompanyVoter::MANAGE, 'own', $d];
        yield 'user cannot view other' => [User::ROLE_USER, CompanyVoter::VIEW, 'other', $d];
    }

    #[DataProvider('companyMatrix')]
    public function testCompanyVoter(string $role, string $attribute, string $target, int $expected): void
    {
        $user = $this->user($role, User::ROLE_SUPER_ADMIN === $role ? null : $this->acme);
        $subject = 'own' === $target ? $this->acme : $this->globex;

        self::assertSame($expected, (new CompanyVoter())->vote($this->token($user), $subject, [$attribute]));
    }

    public function testUserVoter(): void
    {
        $voter = new UserVoter();
        $super = $this->user(User::ROLE_SUPER_ADMIN, null);
        $acmeAdmin = $this->user(User::ROLE_COMPANY_ADMIN, $this->acme);
        $acmeUser = $this->user(User::ROLE_USER, $this->acme);
        $globexUser = $this->user(User::ROLE_USER, $this->globex);

        $vote = fn (User $who, User $target) => $voter->vote($this->token($who), $target, [UserVoter::EDIT]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $vote($super, $globexUser));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $vote($acmeAdmin, $acmeUser));
        self::assertSame(VoterInterface::ACCESS_DENIED, $vote($acmeAdmin, $globexUser), 'other company');
        self::assertSame(VoterInterface::ACCESS_DENIED, $vote($acmeAdmin, $super), 'cannot touch super-admins');
        self::assertSame(VoterInterface::ACCESS_DENIED, $vote($acmeUser, $acmeUser), 'plain users manage nobody');
    }

    public function testInactiveUserIsDenied(): void
    {
        $user = $this->user(User::ROLE_SUPER_ADMIN, null)->setActive(false);

        self::assertSame(VoterInterface::ACCESS_DENIED, (new CompanyVoter())->vote($this->token($user), $this->acme, [CompanyVoter::VIEW]));
    }

    private function company(int $id, string $slug): Company
    {
        $company = new Company(ucfirst($slug), $slug);
        (new \ReflectionProperty(Company::class, 'id'))->setValue($company, $id);

        return $company;
    }

    private function user(string $role, ?Company $company): User
    {
        return (new User())->setEmail($role . '@x.test')->setName($role)->setRole($role)->setCompany($company);
    }

    private function token(User $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }
}
