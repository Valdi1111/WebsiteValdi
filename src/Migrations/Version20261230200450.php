<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The books whose file is gone from the disk, and the shelves whose folder is. "Check files" fills both columns.
 */
final class Version20261230200450 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add whether a book or a shelf is missing on the disk';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book ADD missing TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE book_shelf ADD missing TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book DROP missing');
        $this->addSql('ALTER TABLE book_shelf DROP missing');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
