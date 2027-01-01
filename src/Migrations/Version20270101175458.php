<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The events and the banners of the games, for the timeline. games:timeline:update fills it, then once a day the
 * timeline_update task of each provider.
 */
final class Version20270101175458 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the timeline of the events and banners of the games';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE games_timeline_entry (id INT AUTO_INCREMENT NOT NULL, game VARCHAR(16) NOT NULL, kind VARCHAR(8) NOT NULL, source_key VARCHAR(190) NOT NULL, region VARCHAR(16) NOT NULL, name VARCHAR(255) NOT NULL, category VARCHAR(16) DEFAULT NULL, label VARCHAR(100) DEFAULT NULL, image_url VARCHAR(500) DEFAULT NULL, start_at DATETIME NOT NULL, start_offset SMALLINT DEFAULT NULL, end_at DATETIME NOT NULL, end_offset SMALLINT DEFAULT NULL, UNIQUE INDEX UNIQ_games_timeline_entry (game, kind, source_key, region), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE games_timeline_entry');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
