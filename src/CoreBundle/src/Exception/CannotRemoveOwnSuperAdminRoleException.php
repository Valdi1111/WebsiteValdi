<?php

namespace App\CoreBundle\Exception;

/**
 * A super admin tried to change their own roles into a set without the super admin role (assigned or inherited): they
 * could no longer give the admin roles, and the last one would leave nobody to give it back. The message is shown to them.
 */
class CannotRemoveOwnSuperAdminRoleException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('You cannot remove the super admin role from yourself.');
    }
}
