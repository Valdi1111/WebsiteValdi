<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anime library check: when a download was marked as removed (its file is gone on purpose). Existing rows need no
 * value: nothing is marked until the user marks it from the library check.
 */
final class Version20261212004145 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anime downloads: removed mark of the library check';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE episode_download ADD removed_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE episode_download DROP removed_at');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
