<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * EPUB editor sessions (BookEditSession): the names of the last save that were deleted in the editor since, so that
 * files can be added, deleted and renamed (README §6.10). NULL means none. The entries keep their JSON column: an
 * entry now also carries its original name when it was renamed.
 */
final class Version20261213120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Books: EPUB editor sessions remember the deleted files (book_edit_session.removed)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_edit_session ADD removed JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_edit_session DROP removed');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
