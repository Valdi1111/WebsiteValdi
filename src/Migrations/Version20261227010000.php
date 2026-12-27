<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The books read to the last page that stayed "Reading": their fraction was a little less than 1, because of a sum of
 * floats, or, in the continuous scroll, of a part of a pixel (0.000007 at most in 48 tries). The page before the last
 * one is at 0.9999 at most, even in a long book. The reader sends 1 from now on.
 */
final class Version20261227010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Set to 1 the fractions of book_progress that miss it by a rounding error';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('UPDATE book_progress SET fraction = 1 WHERE fraction >= 0.99999 AND fraction < 1');
    }

    public function down(Schema $schema): void
    {
        // The fractions of before are not kept, and nothing needs them
    }
}
