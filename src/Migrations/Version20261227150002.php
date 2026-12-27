<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What the user owns of the entries of the manga list: a series of the manga library or a shelf of the books.
 */
final class Version20261227150002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the links from the manga list to the series and the shelves';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE manga_list_link (id INT NOT NULL, tracker VARCHAR(50) NOT NULL, manual TINYINT DEFAULT 0 NOT NULL, series_id INT DEFAULT NULL, shelf_id INT DEFAULT NULL, INDEX FK_manga_list_link_series (series_id), INDEX FK_manga_list_link_shelf (shelf_id), PRIMARY KEY (id, tracker)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE manga_list_link ADD CONSTRAINT FK_9CC0CFB55278319C FOREIGN KEY (series_id) REFERENCES manga_series (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE manga_list_link ADD CONSTRAINT FK_9CC0CFB57C12FBC0 FOREIGN KEY (shelf_id) REFERENCES book_shelf (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_list_link DROP FOREIGN KEY FK_9CC0CFB55278319C');
        $this->addSql('ALTER TABLE manga_list_link DROP FOREIGN KEY FK_9CC0CFB57C12FBC0');
        $this->addSql('DROP TABLE manga_list_link');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
