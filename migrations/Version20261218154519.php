<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * ElementagamesBundle tables: Elementa Games accounts (encrypted session tokens, device id, keep-alive state) and
 * their game profiles.
 */
final class Version20261218154519 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the ElementagamesBundle account and game profile tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE elementagames_account (id INT AUTO_INCREMENT NOT NULL, account_uid VARCHAR(64) NOT NULL, sdk_uid VARCHAR(64) DEFAULT NULL, email VARCHAR(255) DEFAULT NULL, channel_token LONGTEXT NOT NULL, hei_token LONGTEXT NOT NULL, udid VARCHAR(64) NOT NULL, token_expires_at DATETIME DEFAULT NULL, token_refresh_failed TINYINT DEFAULT 0 NOT NULL, last_token_refreshed_at DATETIME DEFAULT NULL, added_at DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, last_synced_at DATETIME DEFAULT NULL, user_id INT NOT NULL, INDEX FK_elementagames_account_user (user_id), UNIQUE INDEX IDX_elementagames_account_user_account_uid (user_id, account_uid), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE elementagames_game_profile (id INT AUTO_INCREMENT NOT NULL, active TINYINT DEFAULT 1 NOT NULL, game_id INT NOT NULL, game_biz VARCHAR(50) NOT NULL, game_name VARCHAR(50) NOT NULL, game_uid VARCHAR(50) NOT NULL, nickname VARCHAR(100) DEFAULT NULL, level INT DEFAULT NULL, server_id VARCHAR(50) DEFAULT NULL, region VARCHAR(50) DEFAULT NULL, region_name VARCHAR(50) DEFAULT NULL, parsed_region VARCHAR(50) DEFAULT NULL, parsed_timezone VARCHAR(50) DEFAULT \'UTC\' NOT NULL, avatar_id VARCHAR(100) DEFAULT NULL, icon_url VARCHAR(250) DEFAULT NULL, notification_platforms JSON NOT NULL, added_at DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, elementagames_account_id INT NOT NULL, INDEX FK_elementagames_game_profile_account (elementagames_account_id), INDEX IDX_elementagames_game_profile_game_uid (game_id, game_uid), UNIQUE INDEX IDX_elementagames_game_profile_account_game_uid (elementagames_account_id, game_uid), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE elementagames_account ADD CONSTRAINT FK_D8AB99B8A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE elementagames_game_profile ADD CONSTRAINT FK_B91032FC4C8B2173 FOREIGN KEY (elementagames_account_id) REFERENCES elementagames_account (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE elementagames_account DROP FOREIGN KEY FK_D8AB99B8A76ED395');
        $this->addSql('ALTER TABLE elementagames_game_profile DROP FOREIGN KEY FK_B91032FC4C8B2173');
        $this->addSql('DROP TABLE elementagames_account');
        $this->addSql('DROP TABLE elementagames_game_profile');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
