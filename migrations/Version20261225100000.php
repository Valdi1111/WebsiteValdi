<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The name and the folder of a shelf are unique in its library, no longer across every library: two libraries may each
 * have a shelf "Saga" on "/Saga". Existing shelves always fit the new indexes, which allow more than the old ones.
 *
 * One ALTER TABLE each way, so it is applied as a whole or not at all. down() fails with a duplicate key error, and
 * changes nothing, while two libraries have a shelf with the same name or folder: rename or delete one of them first.
 */
final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Shelf name and path unique per library';
    }

    public function up(Schema $schema): void
    {
        // FK_shelf_library is added again as it was: an index that MySQL made by itself for the foreign key is dropped
        // without a word once another one starts with library_id. The mapping declares it, and down() needs it
        $this->addSql('ALTER TABLE shelf DROP INDEX IDX_name, DROP INDEX IDX_path, DROP INDEX FK_shelf_library, ADD INDEX FK_shelf_library (library_id), ADD UNIQUE INDEX IDX_library_name (library_id, name), ADD UNIQUE INDEX IDX_library_path (library_id, path)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE shelf DROP INDEX IDX_library_name, DROP INDEX IDX_library_path, ADD UNIQUE INDEX IDX_name (name), ADD UNIQUE INDEX IDX_path (path)');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
