<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * When the pulls of a game profile were last imported, and the reminder to import them again.
 */
final class Version20261227090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the last pulls import and its reminder to the game profiles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE elementagames_game_profile ADD last_pulls_import_at DATETIME DEFAULT NULL, ADD last_pulls_import_automatic TINYINT DEFAULT NULL, ADD pulls_reminder TINYINT DEFAULT 1 NOT NULL, ADD pulls_reminder_sent_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE gryphline_game_profile ADD last_pulls_import_at DATETIME DEFAULT NULL, ADD last_pulls_import_automatic TINYINT DEFAULT NULL, ADD pulls_reminder TINYINT DEFAULT 1 NOT NULL, ADD pulls_reminder_sent_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE hoyoverse_game_profile ADD last_pulls_import_at DATETIME DEFAULT NULL, ADD last_pulls_import_automatic TINYINT DEFAULT NULL, ADD pulls_reminder TINYINT DEFAULT 1 NOT NULL, ADD pulls_reminder_sent_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE kurogames_game_profile ADD last_pulls_import_at DATETIME DEFAULT NULL, ADD last_pulls_import_automatic TINYINT DEFAULT NULL, ADD pulls_reminder TINYINT DEFAULT 1 NOT NULL, ADD pulls_reminder_sent_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE perfectworld_game_profile ADD last_pulls_import_at DATETIME DEFAULT NULL, ADD last_pulls_import_automatic TINYINT DEFAULT NULL, ADD pulls_reminder TINYINT DEFAULT 1 NOT NULL, ADD pulls_reminder_sent_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE elementagames_game_profile DROP last_pulls_import_at, DROP last_pulls_import_automatic, DROP pulls_reminder, DROP pulls_reminder_sent_at');
        $this->addSql('ALTER TABLE gryphline_game_profile DROP last_pulls_import_at, DROP last_pulls_import_automatic, DROP pulls_reminder, DROP pulls_reminder_sent_at');
        $this->addSql('ALTER TABLE hoyoverse_game_profile DROP last_pulls_import_at, DROP last_pulls_import_automatic, DROP pulls_reminder, DROP pulls_reminder_sent_at');
        $this->addSql('ALTER TABLE kurogames_game_profile DROP last_pulls_import_at, DROP last_pulls_import_automatic, DROP pulls_reminder, DROP pulls_reminder_sent_at');
        $this->addSql('ALTER TABLE perfectworld_game_profile DROP last_pulls_import_at, DROP last_pulls_import_automatic, DROP pulls_reminder, DROP pulls_reminder_sent_at');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
