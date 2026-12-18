<?php

namespace App\Security\Voter;

use App\Entity\Company;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Company isolation: a user only reaches data of their own company; super-admins reach every company.
 *
 * @extends Voter<string, Company|null>
 */
final class CompanyVoter extends Voter
{
    /** See the company's data (services, details). */
    public const VIEW = 'COMPANY_VIEW';
    /** Manage the company's users, database, AIs and channels. */
    public const MANAGE = 'COMPANY_MANAGE';
    /** Create, edit or disable companies themselves. */
    public const ADMINISTER = 'COMPANY_ADMINISTER';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::VIEW, self::MANAGE, self::ADMINISTER], true)
            && (null === $subject || $subject instanceof Company);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User || !$user->isActive()) {
            return false;
        }
        if ($user->isSuperAdmin()) {
            return true;
        }
        if (self::ADMINISTER === $attribute || null === $subject || !$user->belongsTo($subject)) {
            return false;
        }

        return self::VIEW === $attribute || $user->isCompanyAdmin();
    }
}
