<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The volumes of the manga series that are out in English, read from MangaBaka.
 */
final class Version20261227150003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the released volumes to the manga series';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_series ADD mangabaka_id INT DEFAULT NULL, ADD releases JSON DEFAULT NULL, ADD releases_checked DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_series DROP mangabaka_id, DROP releases, DROP releases_checked');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
