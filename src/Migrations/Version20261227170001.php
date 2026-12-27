<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What was remembered of the files opened in the one folder of the manga: each library has a file manager of its own.
 */
final class Version20261227170001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Forget the files opened in the manga folder';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("DELETE FROM opened_file WHERE file_manager = 'manga'");
    }

    public function down(Schema $schema): void
    {
        // The rows are not kept, and only the recent files and the positions come from them
    }
}
