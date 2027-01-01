<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101200234 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the description of the events and the items of the banners to the timeline';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE games_timeline_entry ADD description VARCHAR(500) DEFAULT NULL, ADD featured JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE games_timeline_entry DROP description, DROP featured');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
