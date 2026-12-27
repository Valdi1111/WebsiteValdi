<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The episodes whose download an admin deleted, so that the automatic check does not download them again.
 */
final class Version20261227070000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the deleted episode to the anime episode releases';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anime_episode_release ADD deleted_episode VARCHAR(32) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anime_episode_release DROP deleted_episode');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
