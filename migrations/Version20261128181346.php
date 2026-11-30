<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * KurogamesBundle schema: accounts, game profiles and convene records (pulls).
 */
final class Version20261128181346 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create KurogamesBundle tables (account, game profile, pull)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE kurogames_account (id INT AUTO_INCREMENT NOT NULL, account_uid VARCHAR(64) DEFAULT NULL, email VARCHAR(255) DEFAULT NULL, auto_token LONGTEXT NOT NULL, access_token LONGTEXT DEFAULT NULL, token_expires_at DATETIME DEFAULT NULL, device_num VARCHAR(36) NOT NULL, added_at DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, last_token_refreshed_at DATETIME DEFAULT NULL, token_refresh_failed TINYINT DEFAULT 0 NOT NULL, user_id INT NOT NULL, INDEX FK_kurogames_account_user (user_id), INDEX IDX_kurogames_account_user_uid (user_id, account_uid), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE kurogames_game_profile (id INT AUTO_INCREMENT NOT NULL, active TINYINT DEFAULT 1 NOT NULL, game_id INT DEFAULT NULL, game_biz VARCHAR(50) NOT NULL, game_name VARCHAR(50) NOT NULL, region VARCHAR(50) DEFAULT NULL, region_name VARCHAR(50) DEFAULT NULL, game_uid VARCHAR(50) NOT NULL, nickname VARCHAR(50) DEFAULT NULL, level INT DEFAULT NULL, server_id VARCHAR(50) NOT NULL, icon_url VARCHAR(250) DEFAULT NULL, parsed_region VARCHAR(50) DEFAULT NULL, parsed_timezone VARCHAR(50) DEFAULT \'UTC\' NOT NULL, stamina_check TINYINT DEFAULT 0 NOT NULL, stamina_threshold INT DEFAULT -1 NOT NULL, dailies_check TINYINT DEFAULT 0 NOT NULL, weeklies_check TINYINT DEFAULT 0 NOT NULL, code_redeem TINYINT DEFAULT 1 NOT NULL, notification_platforms JSON NOT NULL, added_at DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, kurogames_account_id INT NOT NULL, INDEX IDX_game_id_game_uid (game_id, game_uid), INDEX IDX_game_biz_game_uid (game_biz, game_uid), INDEX IDX_game_id_kurogames_account (game_id, kurogames_account_id), INDEX IDX_game_biz_kurogames_account (game_biz, kurogames_account_id), INDEX FK_kurogames_game_profile_kurogames_account (kurogames_account_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE kurogames_pull (id INT AUTO_INCREMENT NOT NULL, card_pool_type SMALLINT NOT NULL, pulled_at DATETIME NOT NULL, group_position SMALLINT NOT NULL, resource_id INT DEFAULT NULL, resource_type VARCHAR(16) NOT NULL, name VARCHAR(128) NOT NULL, rarity SMALLINT DEFAULT NULL, origin VARCHAR(16) DEFAULT \'recorded\' NOT NULL, declared_pity SMALLINT DEFAULT NULL, is_up TINYINT DEFAULT NULL, source VARCHAR(16) NOT NULL, imported_at DATETIME NOT NULL, kurogames_game_profile_id INT NOT NULL, INDEX FK_kurogames_pull_game_profile (kurogames_game_profile_id), INDEX IDX_kurogames_pull_profile_pool_pulled_at (kurogames_game_profile_id, card_pool_type, pulled_at), INDEX IDX_kurogames_pull_profile_rarity (kurogames_game_profile_id, rarity), UNIQUE INDEX IDX_kurogames_pull_identity (kurogames_game_profile_id, card_pool_type, pulled_at, group_position), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE kurogames_account ADD CONSTRAINT FK_17A7F38EA76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE kurogames_game_profile ADD CONSTRAINT FK_86925A58FAC97798 FOREIGN KEY (kurogames_account_id) REFERENCES kurogames_account (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE kurogames_pull ADD CONSTRAINT FK_D727074D5ABBFD08 FOREIGN KEY (kurogames_game_profile_id) REFERENCES kurogames_game_profile (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE kurogames_account DROP FOREIGN KEY FK_17A7F38EA76ED395');
        $this->addSql('ALTER TABLE kurogames_game_profile DROP FOREIGN KEY FK_86925A58FAC97798');
        $this->addSql('ALTER TABLE kurogames_pull DROP FOREIGN KEY FK_D727074D5ABBFD08');
        $this->addSql('DROP TABLE kurogames_account');
        $this->addSql('DROP TABLE kurogames_game_profile');
        $this->addSql('DROP TABLE kurogames_pull');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
