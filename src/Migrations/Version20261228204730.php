<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What a manga library holds, for the automatic match of its series.
 */
final class Version20261228204730 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add what a manga library holds';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_library ADD content VARCHAR(20) DEFAULT \'mixed\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_library DROP content');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
