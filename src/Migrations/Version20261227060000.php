<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Filled by the next refresh of each list (anime:cache-refresh).
 */
final class Version20261227060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the progress and the score to the cached anime and manga lists, and the airing status to the anime';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anime_list ADD num_episodes_watched INT DEFAULT 0 NOT NULL, ADD score INT DEFAULT NULL, ADD airing_status VARCHAR(50) DEFAULT NULL');
        $this->addSql('ALTER TABLE manga_list ADD num_volumes_read INT DEFAULT 0 NOT NULL, ADD num_chapters_read INT DEFAULT 0 NOT NULL, ADD score INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE anime_list DROP num_episodes_watched, DROP score, DROP airing_status');
        $this->addSql('ALTER TABLE manga_list DROP num_volumes_read, DROP num_chapters_read, DROP score');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
