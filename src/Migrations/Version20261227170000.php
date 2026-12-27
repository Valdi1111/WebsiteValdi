<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The libraries of the manga. The series stored before them are in none, until the scan of the one that holds their
 * folder.
 */
final class Version20261227170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the manga libraries and add the library of each manga series';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE manga_library (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, base_path VARCHAR(255) NOT NULL, created DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, UNIQUE INDEX IDX_manga_library_name (name), UNIQUE INDEX IDX_manga_library_base_path (base_path), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('DROP INDEX IDX_manga_series_path ON manga_series');
        $this->addSql('ALTER TABLE manga_series ADD library_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE manga_series ADD CONSTRAINT FK_E950A32AFE2541D7 FOREIGN KEY (library_id) REFERENCES manga_library (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX FK_manga_series_library ON manga_series (library_id)');
        $this->addSql('CREATE UNIQUE INDEX IDX_manga_series_library_path ON manga_series (library_id, path)');
    }

    public function down(Schema $schema): void
    {
        // First: with the same folder in two libraries it fails, and nothing has changed yet
        $this->addSql('CREATE UNIQUE INDEX IDX_manga_series_path ON manga_series (path)');
        $this->addSql('ALTER TABLE manga_series DROP FOREIGN KEY FK_E950A32AFE2541D7');
        $this->addSql('DROP INDEX FK_manga_series_library ON manga_series');
        $this->addSql('DROP INDEX IDX_manga_series_library_path ON manga_series');
        $this->addSql('ALTER TABLE manga_series DROP library_id');
        $this->addSql('DROP TABLE manga_library');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
