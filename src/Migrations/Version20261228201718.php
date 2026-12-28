<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The direction of a manga is no longer part of its reading mode, which is now "pages" or "strip".
 */
final class Version20261228201718 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Split the reading mode of the manga into the mode and the direction';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE manga_library ADD reading_direction VARCHAR(20) DEFAULT \'auto\' NOT NULL');
        $this->addSql('ALTER TABLE manga_series ADD reading_direction VARCHAR(20) DEFAULT \'auto\' NOT NULL');
        foreach (['manga_library', 'manga_series'] as $table) {
            // MySQL sets the columns in this order, each one from the row as it is then
            $this->addSql("UPDATE $table SET reading_direction = reading_mode, reading_mode = 'pages' WHERE reading_mode IN ('rtl', 'ltr')");
            $this->addSql("UPDATE $table SET reading_mode = 'strip' WHERE reading_mode = 'vertical'");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['manga_library', 'manga_series'] as $table) {
            $this->addSql("UPDATE $table SET reading_mode = IF(reading_mode = 'strip', 'vertical', reading_direction)");
        }
        $this->addSql('ALTER TABLE manga_library DROP reading_direction');
        $this->addSql('ALTER TABLE manga_series DROP reading_direction');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
