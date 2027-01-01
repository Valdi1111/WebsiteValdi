<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The profiles of Neverness to Everness had the avatar of the player as their icon. It is found again from avatar_id.
 */
final class Version20270101205014 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Give the icon of the game to the profiles of Neverness to Everness';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE perfectworld_game_profile SET icon_url = 'https://nte.perfectworld.com/public/images/icon.png'");
    }

    public function down(Schema $schema): void
    {
        // The next sync of the profiles writes the icon of the version in use
    }
}
