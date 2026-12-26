<?php

namespace App\CoreBundle\Exception;

/**
 * An admin who is not a super admin tried to give or remove roles only the super admins handle
 * (AdminUserManager::isSuperAdminOnly()). The message is shown to the admin.
 */
class SuperAdminRoleRequiredException extends \RuntimeException
{
    /**
     * @param list<string> $names
     */
    public function __construct(public readonly array $names)
    {
        parent::__construct(sprintf('Only a super admin can give or remove: %s.', implode(', ', $names)));
    }
}
