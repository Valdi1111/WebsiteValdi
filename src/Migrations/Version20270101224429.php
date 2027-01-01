<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101224429 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the tables of the redeem codes: the ones of each game, and the ones redeemed on each game profile';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE games_code (id INT AUTO_INCREMENT NOT NULL, game VARCHAR(16) NOT NULL, code VARCHAR(64) NOT NULL, rewards JSON NOT NULL, seen_at DATETIME NOT NULL, active TINYINT NOT NULL, announced_at DATETIME DEFAULT NULL, UNIQUE INDEX UNIQ_games_code (game, code), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE gryphline_redeemed_code (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(64) NOT NULL, outcome VARCHAR(16) DEFAULT NULL, answer_code INT DEFAULT NULL, rewards JSON NOT NULL, processed_at DATETIME DEFAULT NULL, confirmed_at DATETIME DEFAULT NULL, gryphline_game_profile_id INT NOT NULL, UNIQUE INDEX UNIQ_gryphline_redeemed_code (gryphline_game_profile_id, code), INDEX IDX_4FB73AC5E1BAE253 (gryphline_game_profile_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE hoyoverse_redeemed_code (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(64) NOT NULL, outcome VARCHAR(16) DEFAULT NULL, answer_code INT DEFAULT NULL, rewards JSON NOT NULL, processed_at DATETIME DEFAULT NULL, confirmed_at DATETIME DEFAULT NULL, hoyoverse_game_profile_id INT NOT NULL, UNIQUE INDEX UNIQ_hoyoverse_redeemed_code (hoyoverse_game_profile_id, code), INDEX IDX_CC59651937E3A7CB (hoyoverse_game_profile_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE kurogames_redeemed_code (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(64) NOT NULL, outcome VARCHAR(16) DEFAULT NULL, answer_code INT DEFAULT NULL, rewards JSON NOT NULL, processed_at DATETIME DEFAULT NULL, confirmed_at DATETIME DEFAULT NULL, kurogames_game_profile_id INT NOT NULL, UNIQUE INDEX UNIQ_kurogames_redeemed_code (kurogames_game_profile_id, code), INDEX IDX_1741A84B5ABBFD08 (kurogames_game_profile_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE perfectworld_redeemed_code (id INT AUTO_INCREMENT NOT NULL, code VARCHAR(64) NOT NULL, outcome VARCHAR(16) DEFAULT NULL, answer_code INT DEFAULT NULL, rewards JSON NOT NULL, processed_at DATETIME DEFAULT NULL, confirmed_at DATETIME DEFAULT NULL, perfectworld_game_profile_id INT NOT NULL, UNIQUE INDEX UNIQ_perfectworld_redeemed_code (perfectworld_game_profile_id, code), INDEX IDX_ED70F855E5916912 (perfectworld_game_profile_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE gryphline_redeemed_code ADD CONSTRAINT FK_4FB73AC5E1BAE253 FOREIGN KEY (gryphline_game_profile_id) REFERENCES gryphline_game_profile (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE hoyoverse_redeemed_code ADD CONSTRAINT FK_CC59651937E3A7CB FOREIGN KEY (hoyoverse_game_profile_id) REFERENCES hoyoverse_game_profile (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE kurogames_redeemed_code ADD CONSTRAINT FK_1741A84B5ABBFD08 FOREIGN KEY (kurogames_game_profile_id) REFERENCES kurogames_game_profile (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE perfectworld_redeemed_code ADD CONSTRAINT FK_ED70F855E5916912 FOREIGN KEY (perfectworld_game_profile_id) REFERENCES perfectworld_game_profile (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE gryphline_redeemed_code DROP FOREIGN KEY FK_4FB73AC5E1BAE253');
        $this->addSql('ALTER TABLE hoyoverse_redeemed_code DROP FOREIGN KEY FK_CC59651937E3A7CB');
        $this->addSql('ALTER TABLE kurogames_redeemed_code DROP FOREIGN KEY FK_1741A84B5ABBFD08');
        $this->addSql('ALTER TABLE perfectworld_redeemed_code DROP FOREIGN KEY FK_ED70F855E5916912');
        $this->addSql('DROP TABLE games_code');
        $this->addSql('DROP TABLE gryphline_redeemed_code');
        $this->addSql('DROP TABLE hoyoverse_redeemed_code');
        $this->addSql('DROP TABLE kurogames_redeemed_code');
        $this->addSql('DROP TABLE perfectworld_redeemed_code');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
