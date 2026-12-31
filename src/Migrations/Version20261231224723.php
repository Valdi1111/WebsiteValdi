<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The sequels of the anime of the lists (ListAnimeSequels), and the ones that an admin hid in the Dashboard (HiddenSequel).
 */
final class Version20261231224723 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the sequels of the anime of the lists, and the hidden ones';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE anime_hidden_sequel (tracker VARCHAR(50) NOT NULL, id INT NOT NULL, PRIMARY KEY (tracker, id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE anime_list_sequels (id INT NOT NULL, tracker VARCHAR(50) NOT NULL, sequels JSON DEFAULT NULL, checked_at DATETIME NOT NULL, PRIMARY KEY (id, tracker)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE anime_hidden_sequel');
        $this->addSql('DROP TABLE anime_list_sequels');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
