<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * When a user gets the summary of its check-ins (CheckInNotification).
 */
final class Version20261231220416 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the choice of the check-in summary to the settings of the user';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE games_settings ADD check_in_notification VARCHAR(16) DEFAULT \'always\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE games_settings DROP check_in_notification');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
