<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anchors of bookmarks, notes and reading positions (TextAnchorTrait): the text at and around them and the href of
 * their section, so that the reader can find them again when their CFI no longer points to the same text. A note's
 * section was an index in the spine, which changes when the spine is reordered: it is replaced by the href. Existing
 * rows get their anchor from the reader the next time it finds them in place.
 */
final class Version20261212200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Books: text anchors of bookmarks, notes and reading positions (text, prefix, suffix, section href)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_note ADD prefix VARCHAR(255) DEFAULT NULL, ADD suffix VARCHAR(255) DEFAULT NULL, ADD section_href VARCHAR(255) DEFAULT NULL, DROP section_index');
        $this->addSql('ALTER TABLE book_bookmark ADD text VARCHAR(255) DEFAULT NULL, ADD prefix VARCHAR(255) DEFAULT NULL, ADD suffix VARCHAR(255) DEFAULT NULL, ADD section_href VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE book_progress ADD text VARCHAR(255) DEFAULT NULL, ADD prefix VARCHAR(255) DEFAULT NULL, ADD suffix VARCHAR(255) DEFAULT NULL, ADD section_href VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_note ADD section_index INT DEFAULT NULL, DROP prefix, DROP suffix, DROP section_href');
        $this->addSql('ALTER TABLE book_bookmark DROP text, DROP prefix, DROP suffix, DROP section_href');
        $this->addSql('ALTER TABLE book_progress DROP text, DROP prefix, DROP suffix, DROP section_href');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
