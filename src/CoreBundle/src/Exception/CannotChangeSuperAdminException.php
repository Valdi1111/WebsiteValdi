<?php

namespace App\CoreBundle\Exception;

/**
 * An admin who is not a super admin tried to disable or enable a super admin, or to change their roles. The message is
 * shown to the admin.
 */
class CannotChangeSuperAdminException extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Only a super admin can change a super admin.');
    }
}
