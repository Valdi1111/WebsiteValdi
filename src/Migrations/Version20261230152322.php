<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The web page the files of a manga series come from.
 */
final class Version20261230152322 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the original URL of a manga series';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_series ADD original_url VARCHAR(2000) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_series DROP original_url');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
