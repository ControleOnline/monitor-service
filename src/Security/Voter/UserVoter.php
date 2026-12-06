<?php

namespace App\Security\Voter;

use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Who may edit or disable a given user: super-admins anyone; company-admins only non-super users of their
 * own company; plain users nobody.
 *
 * @extends Voter<string, User>
 */
final class UserVoter extends Voter
{
    public const EDIT = 'USER_EDIT';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return self::EDIT === $attribute && $subject instanceof User;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $current = $token->getUser();
        if (!$current instanceof User || !$current->isActive()) {
            return false;
        }
        if ($current->isSuperAdmin()) {
            return true;
        }

        return $current->isCompanyAdmin() && !$subject->isSuperAdmin() && $current->belongsTo($subject->getCompany());
    }
}
