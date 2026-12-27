<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The files each user opened in the file managers, with where the playback of the videos was left (OpenedFile).
 */
final class Version20261227130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the files the users opened in the file managers';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE opened_file (id INT AUTO_INCREMENT NOT NULL, file_manager VARCHAR(32) NOT NULL, path VARCHAR(700) NOT NULL COLLATE `utf8mb4_bin`, position INT DEFAULT NULL, duration INT DEFAULT NULL, updated_at DATETIME NOT NULL, user_id INT NOT NULL, INDEX IDX_opened_file_recent (user_id, file_manager, updated_at), UNIQUE INDEX IDX_opened_file_path (file_manager, path, user_id), INDEX IDX_D004BFF0A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE opened_file ADD CONSTRAINT FK_D004BFF0A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE opened_file DROP FOREIGN KEY FK_D004BFF0A76ED395');
        $this->addSql('DROP TABLE opened_file');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
