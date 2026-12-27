<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The state of each month of the diary, and the entries of a sync that is not over (DiaryMonthSync).
 */
final class Version20261227100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the state of the diary months and the staged diary entries';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE hoyoverse_diary_month (id INT AUTO_INCREMENT NOT NULL, period VARCHAR(7) NOT NULL, currency VARCHAR(50) NOT NULL, status VARCHAR(16) NOT NULL, complete TINYINT NOT NULL, page INT NOT NULL, started_at DATETIME DEFAULT NULL, updated_at DATETIME DEFAULT NULL, error VARCHAR(255) DEFAULT NULL, official_total INT DEFAULT NULL, mismatches SMALLINT NOT NULL, version INT DEFAULT 1 NOT NULL, hoyoverse_game_profile_id INT NOT NULL, UNIQUE INDEX UNIQ_hoyoverse_diary_month (hoyoverse_game_profile_id, period, currency), INDEX IDX_A22C0D8937E3A7CB (hoyoverse_game_profile_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE hoyoverse_diary_month ADD CONSTRAINT FK_A22C0D8937E3A7CB FOREIGN KEY (hoyoverse_game_profile_id) REFERENCES hoyoverse_game_profile (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE hoyoverse_diary_entry ADD staged TINYINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE hoyoverse_diary_month DROP FOREIGN KEY FK_A22C0D8937E3A7CB');
        $this->addSql('DROP TABLE hoyoverse_diary_month');
        $this->addSql('ALTER TABLE hoyoverse_diary_entry DROP staged');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
