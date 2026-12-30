<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A shelf has several series of RanobeDB. The volumes that were in `releases` are not moved: the next check for new volumes
 * reads them again, with the other series. Until then no shelf has new volumes.
 */
final class Version20261230225750 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the series of the book shelves, and drop the releases of the only one they had';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE book_shelf_series (id INT AUTO_INCREMENT NOT NULL, ranobedb_id INT NOT NULL, title VARCHAR(255) NOT NULL, titles JSON NOT NULL, relation VARCHAR(30) DEFAULT NULL, position SMALLINT NOT NULL, volumes JSON NOT NULL, status VARCHAR(20) DEFAULT NULL, is_manual TINYINT DEFAULT 0 NOT NULL, hidden TINYINT DEFAULT 0 NOT NULL, shelf_id INT NOT NULL, UNIQUE INDEX IDX_shelf_ranobedb (shelf_id, ranobedb_id), INDEX IDX_5EA505267C12FBC0 (shelf_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE book_shelf_series ADD CONSTRAINT FK_5EA505267C12FBC0 FOREIGN KEY (shelf_id) REFERENCES book_shelf (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE book_shelf DROP releases');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf_series DROP FOREIGN KEY FK_5EA505267C12FBC0');
        $this->addSql('DROP TABLE book_shelf_series');
        $this->addSql('ALTER TABLE book_shelf ADD releases JSON DEFAULT NULL');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
