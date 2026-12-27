<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The series of a download that an admin deleted, so that no other provider downloads the episode again by itself.
 */
final class Version20261227150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the series of the deleted episode to the anime episode releases';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anime_episode_release ADD deleted_tracker VARCHAR(50) DEFAULT NULL, ADD deleted_tracker_id INT UNSIGNED DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anime_episode_release DROP deleted_tracker, DROP deleted_tracker_id');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
