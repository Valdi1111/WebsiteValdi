<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One row at most: the choices of the anime admins (SavedAnimeSettings). No row means the default values.
 */
final class Version20261227050000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the settings of the anime admins';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE anime_settings (id INT NOT NULL, main_tracker VARCHAR(50) NOT NULL, main_provider VARCHAR(50) NOT NULL, tracker_users JSON NOT NULL, download_statuses JSON NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE anime_settings');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
