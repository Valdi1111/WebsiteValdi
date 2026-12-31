<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The notification platforms move from each game profile to the user (GamesSettings). A user keeps the platforms that at
 * least one of its profiles had. A user without any has no row, that is the default values: every platform. No platform was
 * also the value of a profile that nobody had set, and with it the messages about a lost session would reach nobody.
 */
final class Version20261231215439 extends AbstractMigration
{
    private const array PROVIDERS = ['elementagames', 'gryphline', 'hoyoverse', 'kurogames', 'perfectworld'];

    public function getDescription(): string
    {
        return 'Move the notification platforms of the game profiles to the settings of the user';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE games_settings (notification_platforms JSON NOT NULL, id INT NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE games_settings ADD CONSTRAINT FK_4C42C7F9BF396750 FOREIGN KEY (id) REFERENCES user (id) ON DELETE CASCADE');

        $profiles = implode(' UNION ALL ', array_map(static fn (string $provider): string => sprintf(
            'SELECT a.user_id, p.notification_platforms FROM %1$s_game_profile p INNER JOIN %1$s_account a ON a.id = p.%1$s_account_id',
            $provider,
        ), self::PROVIDERS));
        $this->addSql(<<<SQL
            INSERT INTO games_settings (id, notification_platforms)
            SELECT chosen.user_id, CASE
                WHEN chosen.discord AND chosen.telegram THEN JSON_ARRAY('discord', 'telegram')
                WHEN chosen.discord THEN JSON_ARRAY('discord')
                ELSE JSON_ARRAY('telegram')
            END
            FROM (
                SELECT
                    profile.user_id,
                    MAX(JSON_CONTAINS(profile.notification_platforms, '"discord"')) AS discord,
                    MAX(JSON_CONTAINS(profile.notification_platforms, '"telegram"')) AS telegram
                FROM ($profiles) profile
                GROUP BY profile.user_id
            ) chosen
            WHERE chosen.discord OR chosen.telegram
            SQL);

        foreach (self::PROVIDERS as $provider) {
            $this->addSql(sprintf('ALTER TABLE %s_game_profile DROP notification_platforms', $provider));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::PROVIDERS as $provider) {
            $this->addSql(sprintf('ALTER TABLE %s_game_profile ADD notification_platforms JSON NOT NULL', $provider));
            $this->addSql(sprintf(
                'UPDATE %1$s_game_profile p INNER JOIN %1$s_account a ON a.id = p.%1$s_account_id LEFT JOIN games_settings s ON s.id = a.user_id'
                . ' SET p.notification_platforms = COALESCE(s.notification_platforms, JSON_ARRAY(\'discord\', \'telegram\'))',
                $provider,
            ));
        }

        $this->addSql('ALTER TABLE games_settings DROP FOREIGN KEY FK_4C42C7F9BF396750');
        $this->addSql('DROP TABLE games_settings');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
