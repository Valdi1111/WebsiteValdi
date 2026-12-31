<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The content rating of a series on MangaBaka, and whether it is licensed in English: for the manga, the shelves and
 * their sub-folders (SeriesMetadataTrait). A refresh of the metadata fills them.
 */
final class Version20261231224743 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the content rating and the licence to the metadata of the series';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf_metadata ADD content_rating VARCHAR(20) DEFAULT NULL, ADD licensed TINYINT DEFAULT NULL');
        $this->addSql('ALTER TABLE book_shelf_part ADD content_rating VARCHAR(20) DEFAULT NULL, ADD licensed TINYINT DEFAULT NULL');
        $this->addSql('ALTER TABLE manga_series_metadata ADD content_rating VARCHAR(20) DEFAULT NULL, ADD licensed TINYINT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf_metadata DROP content_rating, DROP licensed');
        $this->addSql('ALTER TABLE book_shelf_part DROP content_rating, DROP licensed');
        $this->addSql('ALTER TABLE manga_series_metadata DROP content_rating, DROP licensed');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
