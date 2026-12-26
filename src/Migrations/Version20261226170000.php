<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The RanobeDB series of a shelf and its released volumes, filled by ShelfReleaseUpdater.
 */
final class Version20261226170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the RanobeDB series and its releases to the shelves';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf ADD ranobedb_id INT DEFAULT NULL, ADD releases JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf DROP ranobedb_id, DROP releases');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
