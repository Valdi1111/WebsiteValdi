<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the MangaBundle roles: ROLE_ADMIN_MANGA implies ROLE_USER_MANGA, which implies ROLE_USER.
 * Clear core.security_hierarchy.cache after running it, the role hierarchy changes.
 */
final class Version20261227140001 extends AbstractMigration
{
    private const array ROLES = [
        ['ROLE_ADMIN_MANGA', 'Admin manga', 'MangaBundle'],
        ['ROLE_USER_MANGA', 'User manga', 'MangaBundle'],
    ];

    private const array ROLES_HIERARCHY = [
        ['ROLE_ADMIN_MANGA', 'ROLE_USER_MANGA'],
        ['ROLE_USER_MANGA', 'ROLE_USER'],
    ];

    public function getDescription(): string
    {
        return 'Add the MangaBundle roles and their hierarchy';
    }

    public function up(Schema $schema): void
    {
        // addSql, not executeStatement: nothing runs with --dry-run
        foreach (self::ROLES as $role) {
            $this->addSql('INSERT IGNORE INTO `role` (`name`, `description`, `bundle`) VALUES (?, ?, ?)', $role, [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING]);
        }
        foreach (self::ROLES_HIERARCHY as $roles) {
            $this->addSql('INSERT IGNORE INTO `role_hierarchy` (`parent_role_id`, `child_role_id`) VALUES ((SELECT `id` FROM `role` WHERE `name` = ?), (SELECT `id` FROM `role` WHERE `name` = ?))', $roles, [ParameterType::STRING, ParameterType::STRING]);
        }
    }

    public function down(Schema $schema): void
    {
        // The foreign keys of role_hierarchy, role_permission and user_role cascade
        foreach (self::ROLES as $role) {
            $this->addSql('DELETE FROM `role` WHERE `name` = ?', [$role[0]], [ParameterType::STRING]);
        }
    }
}
