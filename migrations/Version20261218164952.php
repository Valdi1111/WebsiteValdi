<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * ElementagamesBundle pull tracker: Silver Palace pulls imported from silver-palace-exporter files.
 */
final class Version20261218164952 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the ElementagamesBundle pull table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE elementagames_pull (id INT AUTO_INCREMENT NOT NULL, pool_id VARCHAR(32) NOT NULL, banner_name VARCHAR(128) DEFAULT NULL, pulled_at DATETIME NOT NULL, group_position SMALLINT NOT NULL, item_name VARCHAR(128) NOT NULL, item_type VARCHAR(64) DEFAULT NULL, level SMALLINT NOT NULL, rarity SMALLINT NOT NULL, is_up TINYINT DEFAULT NULL, origin VARCHAR(16) DEFAULT \'recorded\' NOT NULL, exporter_version VARCHAR(16) NOT NULL, raw_payload JSON DEFAULT NULL, imported_at DATETIME NOT NULL, elementagames_game_profile_id INT NOT NULL, INDEX FK_elementagames_pull_game_profile (elementagames_game_profile_id), INDEX IDX_elementagames_pull_profile_pool_pulled_at (elementagames_game_profile_id, pool_id, pulled_at), INDEX IDX_elementagames_pull_profile_rarity (elementagames_game_profile_id, rarity), UNIQUE INDEX IDX_elementagames_pull_identity (elementagames_game_profile_id, pool_id, pulled_at, group_position), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE elementagames_pull ADD CONSTRAINT FK_5C7D824E2A580B28 FOREIGN KEY (elementagames_game_profile_id) REFERENCES elementagames_game_profile (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE elementagames_pull DROP FOREIGN KEY FK_5C7D824E2A580B28');
        $this->addSql('DROP TABLE elementagames_pull');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
