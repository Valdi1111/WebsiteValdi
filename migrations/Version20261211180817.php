<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Journal of the anime season folder operations: written before any file of a season folder creation, edit or
 * deletion moves, so that an operation left half done (process killed, database error) can be completed or undone
 * by the recovery. New table, no existing data.
 */
final class Version20261211180817 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anime: journal of the season folder operations';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE season_folder_operation (id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(20) NOT NULL, tracker VARCHAR(50) NOT NULL, tracker_id INT UNSIGNED NOT NULL, state VARCHAR(20) NOT NULL, token VARCHAR(32) NOT NULL, moves JSON NOT NULL, association_before JSON DEFAULT NULL, association_after JSON DEFAULT NULL, error LONGTEXT DEFAULT NULL, created DATETIME DEFAULT CURRENT_TIMESTAMP NOT NULL, finished DATETIME DEFAULT NULL, INDEX IDX_state (state), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE season_folder_operation');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
