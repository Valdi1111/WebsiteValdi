<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * MangaBundle tables: the series (a folder), their parts (a volume or a chapter) and the progress of each user.
 */
final class Version20261227140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the MangaBundle series, part and progress tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE manga_part (id INT AUTO_INCREMENT NOT NULL, path VARCHAR(500) NOT NULL COLLATE `utf8mb4_bin`, type VARCHAR(20) NOT NULL, kind VARCHAR(20) NOT NULL, number DOUBLE PRECISION DEFAULT NULL, position INT DEFAULT 0 NOT NULL, fixed_position INT DEFAULT NULL, page_count INT DEFAULT 0 NOT NULL, size BIGINT DEFAULT 0 NOT NULL, modified BIGINT DEFAULT 0 NOT NULL, error VARCHAR(255) DEFAULT NULL, missing TINYINT DEFAULT 0 NOT NULL, created DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, series_id INT NOT NULL, INDEX FK_manga_part_series (series_id), UNIQUE INDEX IDX_manga_part_series_path (series_id, path), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE manga_progress (page INT DEFAULT 1 NOT NULL, finished TINYINT DEFAULT 0 NOT NULL, last_read DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, part_id INT NOT NULL, user_id INT NOT NULL, INDEX FK_manga_progress_part (part_id), INDEX FK_manga_progress_user (user_id), PRIMARY KEY (part_id, user_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE manga_series (id INT AUTO_INCREMENT NOT NULL, path VARCHAR(255) NOT NULL COLLATE `utf8mb4_bin`, title VARCHAR(255) NOT NULL, reading_mode VARCHAR(20) DEFAULT \'auto\' NOT NULL, missing TINYINT DEFAULT 0 NOT NULL, created DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, updated DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, UNIQUE INDEX IDX_manga_series_path (path), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE manga_part ADD CONSTRAINT FK_165B998C5278319C FOREIGN KEY (series_id) REFERENCES manga_series (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE manga_progress ADD CONSTRAINT FK_559875054CE34BEC FOREIGN KEY (part_id) REFERENCES manga_part (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE manga_progress ADD CONSTRAINT FK_55987505A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_part DROP FOREIGN KEY FK_165B998C5278319C');
        $this->addSql('ALTER TABLE manga_progress DROP FOREIGN KEY FK_559875054CE34BEC');
        $this->addSql('ALTER TABLE manga_progress DROP FOREIGN KEY FK_55987505A76ED395');
        $this->addSql('DROP TABLE manga_part');
        $this->addSql('DROP TABLE manga_progress');
        $this->addSql('DROP TABLE manga_series');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
