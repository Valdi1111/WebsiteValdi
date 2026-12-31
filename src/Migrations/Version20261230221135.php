<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The entries of a series on MyAnimeList and AniList, for the manga and for the shelves of the books.
 */
final class Version20261230221135 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the entries on MyAnimeList and AniList to the metadata of the series';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf_metadata ADD mal_id INT DEFAULT NULL, ADD anilist_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE manga_series_metadata ADD mal_id INT DEFAULT NULL, ADD anilist_id INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_shelf_metadata DROP mal_id, DROP anilist_id');
        $this->addSql('ALTER TABLE manga_series_metadata DROP mal_id, DROP anilist_id');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}
