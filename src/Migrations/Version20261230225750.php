<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A shelf has several series of RanobeDB, and each of its sub-folders can have a series and metadata of its own. The volumes
 * that were in `releases` are not moved: the next check for new volumes reads them again, with the other series. Until then
 * no shelf has new volumes.
 */
final class Version20261230225750 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the series and the sub-folders of the book shelves, and drop the releases of the only series they had';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE book_shelf_series (id INT AUTO_INCREMENT NOT NULL, ranobedb_id INT NOT NULL, title VARCHAR(255) NOT NULL, titles JSON NOT NULL, relation VARCHAR(30) DEFAULT NULL, position SMALLINT NOT NULL, volumes JSON NOT NULL, status VARCHAR(20) DEFAULT NULL, shelf_id INT NOT NULL, UNIQUE INDEX IDX_shelf_ranobedb (shelf_id, ranobedb_id), INDEX IDX_5EA505267C12FBC0 (shelf_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE book_shelf_series ADD CONSTRAINT FK_5EA505267C12FBC0 FOREIGN KEY (shelf_id) REFERENCES book_shelf (id) ON DELETE CASCADE');
        $this->addSql('CREATE TABLE book_shelf_part (id INT AUTO_INCREMENT NOT NULL, folder VARCHAR(255) NOT NULL COLLATE `utf8mb4_bin`, description LONGTEXT DEFAULT NULL, authors JSON NOT NULL, artists JSON NOT NULL, genres JSON NOT NULL, status VARCHAR(20) DEFAULT NULL, year SMALLINT DEFAULT NULL, type VARCHAR(20) DEFAULT NULL, total_chapters INT DEFAULT NULL, total_volumes INT DEFAULT NULL, rating DOUBLE PRECISION DEFAULT NULL, mal_id INT DEFAULT NULL, anilist_id INT DEFAULT NULL, provider_title VARCHAR(255) DEFAULT NULL, provider_cover VARCHAR(500) DEFAULT NULL, match_manual TINYINT DEFAULT 0 NOT NULL, match_tried DATETIME DEFAULT NULL, locked_fields JSON NOT NULL, cover_source VARCHAR(20) DEFAULT \'page\' NOT NULL, cover_version VARCHAR(16) DEFAULT NULL, fetched DATETIME DEFAULT NULL, ranobedb_id INT DEFAULT NULL, mangabaka_id INT DEFAULT NULL, original_url VARCHAR(2000) DEFAULT NULL, translation_group VARCHAR(255) DEFAULT NULL, shelf_id INT NOT NULL, UNIQUE INDEX IDX_shelf_folder (shelf_id, folder), INDEX IDX_5E5AAC2B7C12FBC0 (shelf_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE book_shelf_part ADD CONSTRAINT FK_5E5AAC2B7C12FBC0 FOREIGN KEY (shelf_id) REFERENCES book_shelf (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE book_shelf DROP releases');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf_part DROP FOREIGN KEY FK_5E5AAC2B7C12FBC0');
        $this->addSql('DROP TABLE book_shelf_part');
        $this->addSql('ALTER TABLE book_shelf_series DROP FOREIGN KEY FK_5EA505267C12FBC0');
        $this->addSql('DROP TABLE book_shelf_series');
        $this->addSql('ALTER TABLE book_shelf ADD releases JSON DEFAULT NULL');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
