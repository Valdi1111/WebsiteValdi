<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Book metadata read on the server (BookMetadataUpdater): every creator and contributor with its role, the series,
 * the cover entry and its version; publication becomes a DATE and modified a DATETIME (UTC wall clock).
 *
 * The existing text dates (as epubjs read them in the browser) are converted here in PHP, one row at a time: MySQL in
 * strict mode would abort a whole UPDATE on the first impossible date. What does not parse becomes NULL; the new
 * columns stay empty until books:metadata:refresh reads the files again.
 */
final class Version20261212160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Books: creators with roles, series and cover entry; publication as DATE and modified as DATETIME';
    }

    public function up(Schema $schema): void
    {
        // Read before the columns change
        $rows = $this->connection->fetchAllAssociative('SELECT book_id, publication, modified FROM book_metadata');

        $this->addSql('ALTER TABLE book_metadata ADD publication_day DATE DEFAULT NULL, ADD modified_at DATETIME DEFAULT NULL, ADD creators JSON DEFAULT NULL, ADD series VARCHAR(255) DEFAULT NULL, ADD series_index NUMERIC(6, 2) DEFAULT NULL, ADD cover_path VARCHAR(255) DEFAULT NULL, ADD cover_version VARCHAR(16) DEFAULT NULL');
        foreach ($rows as $row) {
            $publication = self::day($row['publication']);
            $modified = self::instant($row['modified']);
            if ($publication !== null || $modified !== null) {
                $this->addSql('UPDATE book_metadata SET publication_day = ?, modified_at = ? WHERE book_id = ?', [$publication, $modified, $row['book_id']]);
            }
        }
        $this->addSql('ALTER TABLE book_metadata DROP publication, DROP modified');
        $this->addSql('ALTER TABLE book_metadata RENAME COLUMN publication_day TO publication, RENAME COLUMN modified_at TO modified');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE book_metadata ADD publication_text VARCHAR(255) DEFAULT NULL, ADD modified_text VARCHAR(255) DEFAULT NULL');
        $this->addSql("UPDATE book_metadata SET publication_text = DATE_FORMAT(publication, '%Y-%m-%d'), modified_text = DATE_FORMAT(modified, '%Y-%m-%dT%H:%i:%sZ')");
        $this->addSql('ALTER TABLE book_metadata DROP publication, DROP modified, DROP creators, DROP series, DROP series_index, DROP cover_path, DROP cover_version');
        $this->addSql('ALTER TABLE book_metadata RENAME COLUMN publication_text TO publication, RENAME COLUMN modified_text TO modified');
    }

    public function isTransactional(): bool
    {
        return false;
    }

    /**
     * "2021-03-25", "2021-3-5", "2021", "2021-04-20T04:00:00+00:00" → "Y-m-d" as written; Calibre's "0101-01-01" and
     * impossible dates → null (same rules as EpubMetadataExtractor::parseDay()).
     */
    private static function day(?string $value): ?string
    {
        if ($value === null || !preg_match('/^\s*(\d{4})(?:-(\d{1,2})(?:-(\d{1,2}))?)?(?:\z|[T\s])/', $value, $match)) {
            return null;
        }
        $year = (int) $match[1];
        $month = ($match[2] ?? '') !== '' ? (int) $match[2] : 1;
        $day = ($match[3] ?? '') !== '' ? (int) $match[3] : 1;

        return $year >= 1000 && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * "2019-02-21T19:30:55Z", "...+09:00", "2019-02-21" → "Y-m-d H:i:s" in UTC (same rules as
     * EpubMetadataExtractor::parseInstant()).
     */
    private static function instant(?string $value): ?string
    {
        $value = trim((string) $value);
        $utc = new \DateTimeZone('UTC');
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})?$/i', $value, $match)) {
            // DateTimeImmutable would roll an impossible date or time over ("02-30" becomes March 2nd)
            if ((int) $match[1] < 1000 || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])
                || (int) $match[4] > 23 || (int) $match[5] > 59 || (int) ($match[6] ?? 0) > 59) {
                return null;
            }
            try {
                return (new \DateTimeImmutable($value, $utc))->setTimezone($utc)->format('Y-m-d H:i:s');
            } catch (\Exception) {
                return null;
            }
        }
        $day = self::day($value);

        return $day === null ? null : $day . ' 00:00:00';
    }
}
