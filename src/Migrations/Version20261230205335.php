<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The series of a shelf on MangaBaka, and what is known of it.
 */
final class Version20261230205335 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the metadata of the series of the book shelves';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE book_shelf_metadata (description LONGTEXT DEFAULT NULL, authors JSON NOT NULL, artists JSON NOT NULL, genres JSON NOT NULL, status VARCHAR(20) DEFAULT NULL, year SMALLINT DEFAULT NULL, type VARCHAR(20) DEFAULT NULL, total_chapters INT DEFAULT NULL, total_volumes INT DEFAULT NULL, rating DOUBLE PRECISION DEFAULT NULL, provider_title VARCHAR(255) DEFAULT NULL, provider_cover VARCHAR(500) DEFAULT NULL, match_manual TINYINT DEFAULT 0 NOT NULL, match_tried DATETIME DEFAULT NULL, locked_fields JSON NOT NULL, cover_source VARCHAR(20) DEFAULT \'page\' NOT NULL, cover_version VARCHAR(16) DEFAULT NULL, fetched DATETIME DEFAULT NULL, shelf_id INT NOT NULL, PRIMARY KEY (shelf_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE book_shelf_metadata ADD CONSTRAINT FK_AB8D4D737C12FBC0 FOREIGN KEY (shelf_id) REFERENCES book_shelf (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE book_shelf ADD mangabaka_id INT DEFAULT NULL, ADD original_url VARCHAR(2000) DEFAULT NULL, ADD translation_group VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf_metadata DROP FOREIGN KEY FK_AB8D4D737C12FBC0');
        $this->addSql('DROP TABLE book_shelf_metadata');
        $this->addSql('ALTER TABLE book_shelf DROP mangabaka_id, DROP original_url, DROP translation_group');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
