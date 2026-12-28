<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The manga: what is missing on the disk or ignored, the settings of a library, the locks, and the metadata of the series
 * and of the volumes.
 */
final class Version20261228173510 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the states, the settings, the locks and the metadata of the manga';
    }

    public function up(Schema $schema): void
    {
        // The series stored before the libraries, which no page shows
        $this->addSql('DELETE FROM manga_series WHERE library_id IS NULL');
        $this->addSql('CREATE TABLE manga_part_metadata (description LONGTEXT DEFAULT NULL, release_date DATE DEFAULT NULL, isbn VARCHAR(20) DEFAULT NULL, locked_fields JSON NOT NULL, cover_source VARCHAR(20) DEFAULT \'page\' NOT NULL, cover_version VARCHAR(16) DEFAULT NULL, fetched DATETIME DEFAULT NULL, part_id INT NOT NULL, PRIMARY KEY (part_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE manga_series_metadata (description LONGTEXT DEFAULT NULL, authors JSON NOT NULL, artists JSON NOT NULL, genres JSON NOT NULL, status VARCHAR(20) DEFAULT NULL, year SMALLINT DEFAULT NULL, type VARCHAR(20) DEFAULT NULL, total_chapters INT DEFAULT NULL, total_volumes INT DEFAULT NULL, rating DOUBLE PRECISION DEFAULT NULL, provider_title VARCHAR(255) DEFAULT NULL, provider_cover VARCHAR(500) DEFAULT NULL, match_manual TINYINT DEFAULT 0 NOT NULL, match_tried DATETIME DEFAULT NULL, locked_fields JSON NOT NULL, cover_source VARCHAR(20) DEFAULT \'page\' NOT NULL, cover_version VARCHAR(16) DEFAULT NULL, fetched DATETIME DEFAULT NULL, series_id INT NOT NULL, PRIMARY KEY (series_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE manga_part_metadata ADD CONSTRAINT FK_2527713E4CE34BEC FOREIGN KEY (part_id) REFERENCES manga_part (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE manga_series_metadata ADD CONSTRAINT FK_40573ADB5278319C FOREIGN KEY (series_id) REFERENCES manga_series (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE manga_library ADD reading_mode VARCHAR(20) DEFAULT \'auto\' NOT NULL, ADD plain_number VARCHAR(20) DEFAULT \'auto\' NOT NULL');
        $this->addSql('ALTER TABLE manga_part ADD state VARCHAR(20) DEFAULT \'present\' NOT NULL, ADD locked_fields JSON DEFAULT NULL, DROP missing');
        $this->addSql('ALTER TABLE manga_series ADD plain_number VARCHAR(20) DEFAULT NULL, ADD state VARCHAR(20) DEFAULT \'present\' NOT NULL, DROP missing, CHANGE library_id library_id INT NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE manga_part_metadata');
        $this->addSql('DROP TABLE manga_series_metadata');
        $this->addSql('ALTER TABLE manga_library DROP reading_mode, DROP plain_number');
        $this->addSql('ALTER TABLE manga_part ADD missing TINYINT DEFAULT 0 NOT NULL, DROP state, DROP locked_fields');
        $this->addSql('ALTER TABLE manga_series ADD missing TINYINT DEFAULT 0 NOT NULL, DROP plain_number, DROP state, CHANGE library_id library_id INT DEFAULT NULL');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
