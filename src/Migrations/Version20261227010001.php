<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A book marked as read without being opened has no last_read: it does not count as recently read. The ones marked
 * until now had the time of the mark; they are the rows without a position whose total is 0, which the first opening
 * sets.
 */
final class Version20261227010001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Make book_progress.last_read nullable, and clear it for the books never opened';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_progress CHANGE last_read last_read DATETIME DEFAULT NULL');
        $this->addSql('UPDATE book_progress SET last_read = NULL WHERE total = 0 AND position IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('UPDATE book_progress p INNER JOIN book b ON b.id = p.book_id SET p.last_read = b.created WHERE p.last_read IS NULL');
        $this->addSql('ALTER TABLE book_progress CHANGE last_read last_read DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
