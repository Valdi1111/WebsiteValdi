<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Groups the Elementa Games roles under GamesBundle, like the other game providers' roles (Version20261124231711):
 * Version20261218154600 created them under ElementagamesBundle, so the profile page and the users admin page showed
 * them in a group of their own. role.bundle is only shown, no access check reads it, and the cached role hierarchy
 * does not hold it: nothing to clear.
 */
final class Version20261218225200 extends AbstractMigration
{
    private const string GAMES_BUNDLE = 'GamesBundle';
    private const string ELEMENTAGAMES_BUNDLE = 'ElementagamesBundle';
    private const array ROLES = ['ROLE_ADMIN_ELEMENTAGAMES', 'ROLE_USER_ELEMENTAGAMES'];

    public function getDescription(): string
    {
        return 'Group the Elementa Games roles under GamesBundle';
    }

    public function up(Schema $schema): void
    {
        foreach (self::ROLES as $name) {
            $this->addSql('UPDATE `role` SET `bundle` = ? WHERE `name` = ?', [self::GAMES_BUNDLE, $name], [ParameterType::STRING, ParameterType::STRING]);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::ROLES as $name) {
            $this->addSql('UPDATE `role` SET `bundle` = ? WHERE `name` = ?', [self::ELEMENTAGAMES_BUNDLE, $name], [ParameterType::STRING, ParameterType::STRING]);
        }
    }
}
