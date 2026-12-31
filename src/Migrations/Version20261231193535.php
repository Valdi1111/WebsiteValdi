<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tags of the file managers (FileTag), and the files and folders that have them (TaggedFile).
 */
final class Version20261231193535 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the tags of the files in the file managers';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE filemanager_tag (id INT AUTO_INCREMENT NOT NULL, file_manager VARCHAR(32) NOT NULL, name VARCHAR(50) NOT NULL, color VARCHAR(16) NOT NULL, UNIQUE INDEX IDX_filemanager_tag_name (file_manager, name), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE filemanager_tagged_file (id INT AUTO_INCREMENT NOT NULL, file_manager VARCHAR(32) NOT NULL, path VARCHAR(700) NOT NULL COLLATE `utf8mb4_bin`, tag_id INT NOT NULL, UNIQUE INDEX IDX_filemanager_tagged_file_path (file_manager, path, tag_id), INDEX IDX_5F02016FBAD26311 (tag_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE filemanager_tagged_file ADD CONSTRAINT FK_5F02016FBAD26311 FOREIGN KEY (tag_id) REFERENCES filemanager_tag (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE filemanager_tagged_file DROP FOREIGN KEY FK_5F02016FBAD26311');
        $this->addSql('DROP TABLE filemanager_tag');
        $this->addSql('DROP TABLE filemanager_tagged_file');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
