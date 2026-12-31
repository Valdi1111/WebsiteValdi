<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Who translated a manga series.
 */
final class Version20261230174710 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the translation group of a manga series';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_series ADD translation_group VARCHAR(255) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_series DROP translation_group');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
