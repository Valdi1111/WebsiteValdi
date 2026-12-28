<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The manga site has no list any more: it was the one of a single account of the trackers, shown to every reader.
 */
final class Version20261228163826 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop the manga list and its links';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE manga_list_link');
        $this->addSql('DROP TABLE manga_list');
    }

    public function down(Schema $schema): void
    {
        // Without the rows
        $this->addSql('CREATE TABLE manga_list (id INT NOT NULL, title VARCHAR(255) DEFAULT \'\' NOT NULL, title_en VARCHAR(255) DEFAULT \'\' NOT NULL, nsfw VARCHAR(50) DEFAULT \'white\' NOT NULL, media_type VARCHAR(50) DEFAULT \'unknown\' NOT NULL, num_volumes INT DEFAULT 0 NOT NULL, num_chapters INT DEFAULT 0 NOT NULL, status VARCHAR(50) DEFAULT \'reading\' NOT NULL, tracker VARCHAR(50) NOT NULL, num_volumes_read INT DEFAULT 0 NOT NULL, num_chapters_read INT DEFAULT 0 NOT NULL, score INT DEFAULT NULL, INDEX IDX_tracker (tracker), PRIMARY KEY (id, tracker)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE manga_list_link (id INT NOT NULL, tracker VARCHAR(50) NOT NULL, manual TINYINT DEFAULT 0 NOT NULL, series_id INT DEFAULT NULL, shelf_id INT DEFAULT NULL, INDEX FK_manga_list_link_series (series_id), INDEX FK_manga_list_link_shelf (shelf_id), PRIMARY KEY (id, tracker)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE manga_list_link ADD CONSTRAINT FK_9CC0CFB55278319C FOREIGN KEY (series_id) REFERENCES manga_series (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE manga_list_link ADD CONSTRAINT FK_9CC0CFB57C12FBC0 FOREIGN KEY (shelf_id) REFERENCES book_shelf (id) ON DELETE CASCADE');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
