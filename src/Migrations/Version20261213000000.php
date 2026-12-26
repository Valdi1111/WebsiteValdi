<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anime films library: the library (series or films) of each season folder, download and season folder operation,
 * and whether a season folder of the films library is a film in parts. Every existing row is in the series library,
 * the only one until now, and is no film: the defaults give it.
 */
final class Version20261213000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anime: library (series or films) of season folders, downloads and season folder operations; films in parts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE season_folder ADD `library` VARCHAR(20) DEFAULT 'series' NOT NULL, ADD parts TINYINT DEFAULT 0 NOT NULL");
        $this->addSql("ALTER TABLE episode_download ADD `library` VARCHAR(20) DEFAULT 'series' NOT NULL");
        $this->addSql("ALTER TABLE season_folder_operation ADD `library` VARCHAR(20) DEFAULT 'series' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE season_folder DROP `library`, DROP parts');
        $this->addSql('ALTER TABLE episode_download DROP `library`');
        $this->addSql('ALTER TABLE season_folder_operation DROP `library`');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
