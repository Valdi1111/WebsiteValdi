<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anime films library: the library (series or films) of each season folder, download and season folder operation.
 * Every existing row is in the series library, the only one until now: the default gives it.
 */
final class Version20261213000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anime: library (series or films) of season folders, downloads and season folder operations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE season_folder ADD library VARCHAR(20) DEFAULT 'series' NOT NULL");
        $this->addSql("ALTER TABLE episode_download ADD library VARCHAR(20) DEFAULT 'series' NOT NULL");
        $this->addSql("ALTER TABLE season_folder_operation ADD library VARCHAR(20) DEFAULT 'series' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE season_folder DROP library');
        $this->addSql('ALTER TABLE episode_download DROP library');
        $this->addSql('ALTER TABLE season_folder_operation DROP library');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
