<?php

namespace App\BooksBundle\Service\Release;

use App\BooksBundle\Model\RanobeDbSeries;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the official releases of the light novels from RanobeDB (https://ranobedb.org), an open database: public and
 * read-only API, for non-commercial use, data under the Open Database License. It asks for at most 60 requests a
 * minute, so the requests of one process are a second apart.
 */
class RanobeDbClient
{
    private const string SITE = 'https://ranobedb.org';
    private const string API = self::SITE . '/api/v0';
    private const string IMAGES = 'https://images.ranobedb.org';
    /** Language of the releases, and of the names of the shelves */
    private const string LANGUAGE = 'en';
    private const int TIMEOUT = 15;
    /** For a date that is not known, or still to come */
    private const int NO_DATE = 99999999;
    /** The titles of a series, the same in a search */
    private const array TITLES = ['title', 'romaji', 'title_orig', 'romaji_orig'];
    /** Shelf::$name */
    private const int MAX_TITLE = 255;

    private bool $asked = false;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface      $clock,
    ) {
    }

    /**
     * The series with this name, or whose title holds it as whole words ("Arifureta" for "Arifureta: From Commonplace
     * to World's Strongest"): the search is loose, and its first result alone is often another series.
     *
     * @throws ExceptionInterface
     */
    public function findSeries(string $name): ?int
    {
        // "Monogatari Series": the word is not in the title
        $name = trim(preg_replace('/\s+series\s*$/i', '', $name));
        $wanted = self::normalize($name);
        if ($wanted === '') {
            return null;
        }

        $found = null;
        foreach ($this->get('/series', ['q' => $name, 'rl' => self::LANGUAGE, 'limit' => 10])['series'] ?? [] as $series) {
            foreach (self::TITLES as $field) {
                $title = self::normalize((string) ($series[$field] ?? ''));
                if ($title === $wanted) {
                    return (int) $series['id'];
                }
                if ($found === null && str_contains(" $title ", " $wanted ")) {
                    $found = (int) $series['id'];
                }
            }
        }

        return $found;
    }

    /**
     * The first series with these words in a title, for an admin who chooses one. Also the ones that are not in English,
     * which findSeries() leaves out: they have no volumes for a shelf, but many are on MangaBaka through their AniList entry.
     *
     * A search does not give the status, but a series with an end date is over. For the ones that go on it would take a second
     * search, a second later.
     *
     * @return list<array{id: int, title: string, native_title: ?string, in_english: bool, status: ?string, books_count: int, year: ?int, cover_url: ?string, url: string}>
     *
     * @throws ExceptionInterface
     */
    public function search(string $words): array
    {
        return array_map(static function (array $series): array {
            $names = [(string) $series['title'], $series['romaji'] ?? $series['romaji_orig'] ?? $series['title_orig'] ?? null];
            // In Latin letters first, as on the pages of the site
            [$title, $native] = self::isInEnglish($series) || $names[1] === null ? $names : array_reverse($names);
            $year = intdiv((int) ($series['c_start_date'] ?? 0), 10000);
            $image = $series['book']['image']['filename'] ?? null;

            return [
                'id' => (int) $series['id'],
                'title' => $title,
                'native_title' => $native === $title ? null : $native,
                'in_english' => self::isInEnglish($series),
                // As MangaBaka calls it
                'status' => ($series['c_end_date'] ?? self::NO_DATE) < self::NO_DATE ? 'completed' : null,
                'books_count' => (int) ($series['c_num_books'] ?? 0),
                // 9999 when it is not known
                'year' => $year > 0 && $year < 9999 ? $year : null,
                'cover_url' => $image === null ? null : self::IMAGES . '/' . $image,
                'url' => self::url((int) $series['id']),
            ];
        }, $this->get('/series', ['q' => $words, 'limit' => 10])['series'] ?? []);
    }

    /**
     * @return RanobeDbSeries|null null when there is no such series
     *
     * @throws ExceptionInterface
     */
    public function getSeries(int $id): ?RanobeDbSeries
    {
        $data = $this->get('/series/' . $id);
        if ($data === null) {
            return null;
        }
        $series = $data['series'] ?? $data;
        $all = $series['books'] ?? [];
        // A series of short stories can have no main volume
        $books = array_filter($all, static fn (array $book): bool => $book['book_type'] === 'main') ?: $all;
        $leftOut = array_column(array_diff_key($all, $books), 'sort_order');
        usort($books, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);
        $title = mb_substr((string) ($series[self::isInEnglish($series) ? 'title' : 'romaji'] ?? ''), 0, self::MAX_TITLE) ?: null;
        $status = $series['publication_status'] ?? 'unknown';

        return new RanobeDbSeries(
            id: $id,
            name: $title ?? mb_substr((string) ($series['title'] ?? ''), 0, self::MAX_TITLE),
            title: $title,
            titles: self::titles($series),
            anilistId: $series['anilist_id'] ?? null,
            volumes: array_map(static fn (array $book): array => [
                'title' => (string) $book['title'],
                'latin' => $book['romaji'] ?? null,
                // The order counts the books that are left out too
                'place' => $book['sort_order'] - count(array_filter($leftOut, static fn (int $order): bool => $order < $book['sort_order'])),
                'date' => $book['c_release_dates'][self::LANGUAGE] ?? null,
            ], $books),
            status: $status === 'unknown' ? null : $status,
            related: array_map(static fn (array $other): array => ['id' => (int) $other['id'], 'relation' => (string) $other['relation_type']], $series['child_series'] ?? []),
        );
    }

    /**
     * @param array<string, mixed> $series
     */
    private static function isInEnglish(array $series): bool
    {
        // The language of its main title
        return ($series['lang'] ?? null) === self::LANGUAGE;
    }

    /**
     * @param array<string, mixed> $series
     *
     * @return list<string>
     */
    private static function titles(array $series): array
    {
        $titles = array_map(static fn (string $field): string => (string) ($series[$field] ?? ''), self::TITLES);
        foreach ($series['titles'] ?? [] as $title) {
            array_push($titles, (string) $title['title'], (string) ($title['romaji'] ?? ''));
        }
        // One text. When what separates them is not a line break, they are one title that no shelf has
        array_push($titles, ...explode("\n", (string) ($series['aliases'] ?? '')));

        return array_values(array_unique(array_filter(array_map(trim(...), $titles), static fn (string $title): bool => $title !== '')));
    }

    /**
     * Lower case, without accents, apostrophes and punctuation: "I’m in Love…" and "I'm in Love…" are the same title. The
     * other scripts stay as they are: to write a Japanese title in Latin letters takes 0.3 ms, and the shelves index reads
     * hundreds of them.
     */
    public static function normalize(string $title): string
    {
        $title = mb_strtolower((string) \Normalizer::normalize($title, \Normalizer::FORM_KD));

        return trim((string) preg_replace(['/[\'‘’]|\p{Mn}+/u', '/[^\p{L}\p{N}]+/u'], ['', ' '], $title));
    }

    /**
     * "Saga, the Long Road" and "Saga! The Long Road" have a subtitle too.
     */
    public static function withoutSubtitle(string $title): string
    {
        return (string) preg_split('/[:(\[,]|[!?] | - /', $title, 2)[0];
    }

    /**
     * The page of a series.
     */
    public static function url(int $id): string
    {
        return self::SITE . '/series/' . $id;
    }

    /**
     * @param array<string, string|int> $query
     * @return array<string, mixed>|null null for a 404
     *
     * @throws ExceptionInterface
     */
    private function get(string $path, array $query = []): ?array
    {
        if ($this->asked) {
            $this->clock->sleep(1);
        }
        $this->asked = true;
        $response = $this->httpClient->request('GET', self::API . $path, ['query' => $query, 'timeout' => self::TIMEOUT]);

        return $response->getStatusCode() === 404 ? null : $response->toArray();
    }
}
