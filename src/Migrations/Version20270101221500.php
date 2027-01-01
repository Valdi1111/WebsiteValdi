<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101221500 extends AbstractMigration
{
    /** Table => prefix of its columns before */
    private const array TABLES = [
        'hoyoverse_game_profile' => 'hoyolab',
        'gryphline_game_profile' => 'skport',
    ];

    public function getDescription(): string
    {
        return 'Give the check-in settings of the game profiles the same name for every provider';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TABLES as $table => $prefix) {
            $this->addSql(sprintf('ALTER TABLE %1$s RENAME COLUMN %2$s_check_in TO web_check_in, RENAME COLUMN %2$s_missed_check_in TO web_missed_check_in', $table, $prefix));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLES as $table => $prefix) {
            $this->addSql(sprintf('ALTER TABLE %1$s RENAME COLUMN web_check_in TO %2$s_check_in, RENAME COLUMN web_missed_check_in TO %2$s_missed_check_in', $table, $prefix));
        }
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
