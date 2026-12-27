<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * How many days without an import of the pulls a game profile waits before its reminder.
 */
final class Version20261227160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the days of the pulls import reminder to the game profiles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE elementagames_game_profile ADD pulls_reminder_days INT DEFAULT 30 NOT NULL');
        $this->addSql('ALTER TABLE gryphline_game_profile ADD pulls_reminder_days INT DEFAULT 30 NOT NULL');
        $this->addSql('ALTER TABLE hoyoverse_game_profile ADD pulls_reminder_days INT DEFAULT 30 NOT NULL');
        $this->addSql('ALTER TABLE kurogames_game_profile ADD pulls_reminder_days INT DEFAULT 30 NOT NULL');
        $this->addSql('ALTER TABLE perfectworld_game_profile ADD pulls_reminder_days INT DEFAULT 30 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE elementagames_game_profile DROP pulls_reminder_days');
        $this->addSql('ALTER TABLE gryphline_game_profile DROP pulls_reminder_days');
        $this->addSql('ALTER TABLE hoyoverse_game_profile DROP pulls_reminder_days');
        $this->addSql('ALTER TABLE kurogames_game_profile DROP pulls_reminder_days');
        $this->addSql('ALTER TABLE perfectworld_game_profile DROP pulls_reminder_days');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
