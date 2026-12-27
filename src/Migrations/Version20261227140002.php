<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * How far a user is inside a page of a manga: a page of a manhwa can be many screens high.
 */
final class Version20261227140002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the place inside the page to the manga progress';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_progress ADD page_offset DOUBLE PRECISION DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_progress DROP page_offset');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
