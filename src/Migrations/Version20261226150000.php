<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The tables of BooksBundle and AnimeBundle start with the name of their bundle, as those of the games bundles do. The
 * manga list gets its own prefix, because it may move to a bundle of its own.
 *
 * LIBRARY is a reserved word in MySQL 9.7: the table of that name and the column of the anime tables go too.
 *
 * Written by hand: make:migration generates DROP TABLE and CREATE TABLE for a renamed table, which loses the rows. The
 * foreign keys and the indexes follow the tables and keep their names.
 */
final class Version20261226150000 extends AbstractMigration
{
    private const array TABLES = [
        'library' => 'book_library',
        'shelf' => 'book_shelf',
        'list_anime' => 'anime_list',
        'list_manga' => 'manga_list',
        'episode_download' => 'anime_episode_download',
        'episode_download_attempt' => 'anime_episode_download_attempt',
        'episode_download_tracker' => 'anime_episode_download_tracker',
        'episode_release' => 'anime_episode_release',
        'season_folder' => 'anime_season_folder',
        'season_folder_operation' => 'anime_season_folder_operation',
    ];

    /** New names of the tables whose column library becomes library_type */
    private const array LIBRARY_TYPE_TABLES = ['anime_episode_download', 'anime_season_folder', 'anime_season_folder_operation'];

    public function getDescription(): string
    {
        return 'Books and anime tables named after their bundle; column library of the anime tables renamed to library_type';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(self::renameTables(self::TABLES));
        foreach (self::LIBRARY_TYPE_TABLES as $table) {
            $this->addSql(sprintf('ALTER TABLE %s RENAME COLUMN `library` TO library_type', $table));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::LIBRARY_TYPE_TABLES as $table) {
            $this->addSql(sprintf('ALTER TABLE %s RENAME COLUMN library_type TO `library`', $table));
        }
        $this->addSql(self::renameTables(array_flip(self::TABLES)));
    }

    public function isTransactional(): bool
    {
        return false;
    }

    /**
     * One statement: MySQL renames every table or none.
     *
     * @param array<string, string> $tables
     */
    private static function renameTables(array $tables): string
    {
        return 'RENAME TABLE ' . implode(', ', array_map(
            static fn (string $from, string $to): string => sprintf('`%s` TO `%s`', $from, $to),
            array_keys($tables),
            $tables,
        ));
    }
}
