<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Adds the KurogamesBundle roles: ROLE_ADMIN_KUROGAMES implies ROLE_USER_KUROGAMES,
 * which implies ROLE_USER_GAMES (access to the unified games frontend). Like the other game providers' roles
 * (Version20261124231711), they are grouped under GamesBundle on the profile page and the users admin page.
 */
final class Version20261128181400 extends AbstractMigration
{
    private const array ROLES = [
        ['ROLE_ADMIN_KUROGAMES', 'Admin kurogames', 'GamesBundle'],
        ['ROLE_USER_KUROGAMES', 'User kurogames', 'GamesBundle'],
    ];

    private const array ROLES_HIERARCHY = [
        'ROLE_ADMIN_KUROGAMES' => ['ROLE_USER_KUROGAMES'],
        'ROLE_USER_KUROGAMES' => ['ROLE_USER_GAMES'],
    ];

    public function getDescription(): string
    {
        return 'Add KurogamesBundle roles and link them to ROLE_USER_GAMES';
    }

    public function up(Schema $schema): void
    {
        $sql = "INSERT IGNORE INTO `role` (`name`, `description`, `bundle`) VALUES (?, ?, ?)";
        $types = [ParameterType::STRING, ParameterType::STRING, ParameterType::STRING];
        foreach (self::ROLES as $role) {
            $this->connection->executeStatement($sql, $role, $types);
        }

        $sql = "INSERT IGNORE INTO `role_hierarchy` (`parent_role_id`, `child_role_id`) VALUES ((SELECT `id` FROM `role` WHERE `name` = ?), (SELECT `id` FROM `role` WHERE `name` = ?))";
        $types = [ParameterType::STRING, ParameterType::STRING];
        foreach (self::ROLES_HIERARCHY as $parentRole => $childRoles) {
            foreach ($childRoles as $childRole) {
                $this->connection->executeStatement($sql, [$parentRole, $childRole], $types);
            }
        }
    }

    public function down(Schema $schema): void
    {
        $sql = "DELETE FROM `role_hierarchy` WHERE `parent_role_id` = (SELECT `id` FROM `role` WHERE `name` = ?) AND `child_role_id` = (SELECT `id` FROM `role` WHERE `name` = ?)";
        $types = [ParameterType::STRING, ParameterType::STRING];
        foreach (self::ROLES_HIERARCHY as $parentRole => $childRoles) {
            foreach ($childRoles as $childRole) {
                $this->connection->executeStatement($sql, [$parentRole, $childRole], $types);
            }
        }

        $sql = "DELETE FROM `role` WHERE `name` = ?";
        $types = [ParameterType::STRING];
        foreach (self::ROLES as $role) {
            $this->connection->executeStatement($sql, [$role[0]], $types);
        }
    }
}
