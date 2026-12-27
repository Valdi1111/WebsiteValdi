<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The months of the diary stored before their state was count as complete.
 */
final class Version20261227100001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Mark the diary months already stored as complete';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            INSERT INTO hoyoverse_diary_month (hoyoverse_game_profile_id, period, currency, status, complete, page, mismatches)
            SELECT DISTINCT hoyoverse_game_profile_id, period, currency, 'complete', 1, 1, 0 FROM hoyoverse_diary_entry
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM hoyoverse_diary_month WHERE started_at IS NULL');
    }
}
