<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the roles to impersonate another user (switch_user in security.yaml), as in the Symfony docs:
 * ROLE_ALLOWED_TO_SWITCH, which allows only that, and ROLE_SUPER_ADMIN, which implies it together with ROLE_ADMIN.
 *
 * Only ROLE_SUPER_ADMIN may give the admin roles from now on: who has ROLE_ADMIN, and could do it until now, gets it.
 * They are logged out, as at every change of roles.
 * Clear core.security_hierarchy.cache after running it, the role hierarchy changes.
 */
final class Version20261226120000 extends AbstractMigration
{
    /** Site-wide roles: no bundle */
    private const array ROLES = [
        ['ROLE_ALLOWED_TO_SWITCH', 'Switch user'],
        ['ROLE_SUPER_ADMIN', 'Super admin'],
    ];

    private const array ROLES_HIERARCHY = [
        'ROLE_SUPER_ADMIN' => ['ROLE_ADMIN', 'ROLE_ALLOWED_TO_SWITCH'],
    ];

    public function getDescription(): string
    {
        return 'Add ROLE_ALLOWED_TO_SWITCH and ROLE_SUPER_ADMIN (parent of it and of ROLE_ADMIN), given to the current admins';
    }

    public function up(Schema $schema): void
    {
        // addSql, not executeStatement: nothing runs with --dry-run
        // NULL in the SQL, not as a parameter: the SQL logger of the migrations cannot print a null parameter
        $sql = 'INSERT IGNORE INTO `role` (`name`, `description`, `bundle`) VALUES (?, ?, NULL)';
        $types = [ParameterType::STRING, ParameterType::STRING];
        foreach (self::ROLES as $role) {
            $this->addSql($sql, $role, $types);
        }

        $sql = 'INSERT IGNORE INTO `role_hierarchy` (`parent_role_id`, `child_role_id`) VALUES ((SELECT `id` FROM `role` WHERE `name` = ?), (SELECT `id` FROM `role` WHERE `name` = ?))';
        foreach (self::ROLES_HIERARCHY as $parentRole => $childRoles) {
            foreach ($childRoles as $childRole) {
                $this->addSql($sql, [$parentRole, $childRole], $types);
            }
        }

        $this->addSql("INSERT IGNORE INTO `user_role` (`user_id`, `role_id`) SELECT ur.`user_id`, s.`id` FROM `user_role` ur JOIN `role` a ON a.`id` = ur.`role_id` AND a.`name` = 'ROLE_ADMIN' JOIN `role` s ON s.`name` = 'ROLE_SUPER_ADMIN'");
    }

    public function down(Schema $schema): void
    {
        // Who has only ROLE_SUPER_ADMIN, which implies ROLE_ADMIN, stays an admin
        $this->addSql("INSERT IGNORE INTO `user_role` (`user_id`, `role_id`) SELECT ur.`user_id`, a.`id` FROM `user_role` ur JOIN `role` s ON s.`id` = ur.`role_id` AND s.`name` = 'ROLE_SUPER_ADMIN' JOIN `role` a ON a.`name` = 'ROLE_ADMIN'");

        // The foreign keys of role_hierarchy, role_permission and user_role cascade
        foreach (self::ROLES as $role) {
            $this->addSql('DELETE FROM `role` WHERE `name` = ?', [$role[0]], [ParameterType::STRING]);
        }
    }
}
