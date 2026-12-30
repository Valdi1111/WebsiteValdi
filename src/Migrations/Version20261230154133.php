<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The volumes and the chapters of the manga that are left out of the counts.
 */
final class Version20261230154133 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add whether a manga part is counted';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_part ADD counted TINYINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_part DROP counted');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
