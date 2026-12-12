<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Sessions of the EPUB editor (BookEditSession): one per book open in the editor, with the fingerprint of its file,
 * the entries of its working copy and whether it has changes to save. Removed with the book; the user who opened
 * it may be removed before (SET NULL).
 */
final class Version20261212230000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Books: EPUB editor sessions (book_edit_session)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE book_edit_session (source_size BIGINT NOT NULL, source_mtime BIGINT NOT NULL, source_sha1 VARCHAR(40) NOT NULL, entries JSON NOT NULL, dirty TINYINT DEFAULT 0 NOT NULL, created DATETIME NOT NULL, updated DATETIME NOT NULL, last_saved DATETIME DEFAULT NULL, book_id INT NOT NULL, user_id INT DEFAULT NULL, INDEX IDX_335BA436A76ED395 (user_id), PRIMARY KEY (book_id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE book_edit_session ADD CONSTRAINT FK_335BA43616A2B381 FOREIGN KEY (book_id) REFERENCES book (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE book_edit_session ADD CONSTRAINT FK_335BA436A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE book_edit_session');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
