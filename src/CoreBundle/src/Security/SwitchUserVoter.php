<?php

namespace App\CoreBundle\Security;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Admin\AdminUserManager;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;

/**
 * Who can impersonate a user (switch_user in security.yaml, which gives the user as the subject): whoever has
 * ROLE_ALLOWED_TO_SWITCH. Only a super admin can become a user with a role that only they give (the admin roles,
 * AdminUserManager::isSuperAdminOnly()) and that who switches does not have: impersonating is no other way to get it.
 *
 * @extends Voter<string, User>
 */
class SwitchUserVoter extends Voter
{
    public const string SWITCH_USER = 'CORE_SWITCH_USER';

    public function __construct(private readonly RoleHierarchyInterface $roleHierarchy)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $attribute === self::SWITCH_USER && $subject instanceof User;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $roles = $this->roleHierarchy->getReachableRoleNames($token->getRoleNames());
        if (!in_array('ROLE_ALLOWED_TO_SWITCH', $roles, true)) {
            $vote?->addReason('The user doesn\'t have ROLE_ALLOWED_TO_SWITCH.');

            return false;
        }

        if (in_array(AdminUserManager::SUPER_ADMIN_ROLE, $roles, true)) {
            return true;
        }

        $missingRoles = array_diff($this->roleHierarchy->getReachableRoleNames($subject->getRoles()), $roles);
        if (array_any($missingRoles, AdminUserManager::isSuperAdminOnly(...))) {
            $vote?->addReason('The other user has admin roles that the user doesn\'t have.');

            return false;
        }

        return true;
    }
}
