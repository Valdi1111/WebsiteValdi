<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * New codes of Arknights: Endfield are redeemed and those of Neverness to Everness notified, on by default as for the
 * other games.
 */
final class Version20270101171932 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the code setting to the Gryphline and Perfect World profiles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE gryphline_game_profile ADD code_redeem TINYINT DEFAULT 1 NOT NULL');
        $this->addSql('ALTER TABLE perfectworld_game_profile ADD code_redeem TINYINT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE gryphline_game_profile DROP code_redeem');
        $this->addSql('ALTER TABLE perfectworld_game_profile DROP code_redeem');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
