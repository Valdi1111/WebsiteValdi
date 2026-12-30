<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Whether an admin chose the series of a shelf on RanobeDB.
 */
final class Version20261230222053 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the choice of an admin to the RanobeDB series of the book shelves';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf ADD ranobedb_manual TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf DROP ranobedb_manual');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
