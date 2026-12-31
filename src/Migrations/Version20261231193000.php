<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tables of the file managers start with filemanager_, as those of the bundles do with theirs.
 *
 * Written by hand: make:migration generates DROP TABLE and CREATE TABLE for a renamed table, which loses the rows. Doctrine
 * makes the name of the index from the one of the table. The foreign key keeps its name.
 */
final class Version20261231193000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename the table of the files opened in the file managers to filemanager_opened_file';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE opened_file RENAME TO filemanager_opened_file, RENAME INDEX IDX_D004BFF0A76ED395 TO IDX_2B009B9BA76ED395');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE filemanager_opened_file RENAME TO opened_file, RENAME INDEX IDX_2B009B9BA76ED395 TO IDX_D004BFF0A76ED395');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
