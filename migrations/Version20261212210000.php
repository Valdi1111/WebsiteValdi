<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anime season folder operations: the folders an operation creates (and the .plexmatch it creates in them), so that
 * undoing it removes them again. Existing operations created no folder: null.
 */
final class Version20261212210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Anime season folder operations: folders and .plexmatch created by the operation';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE season_folder_operation ADD created_folders JSON DEFAULT NULL, ADD created_plexmatch JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE season_folder_operation DROP created_folders, DROP created_plexmatch');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
