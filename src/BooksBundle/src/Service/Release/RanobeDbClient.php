<?php

namespace App\BooksBundle\Service\Release;

use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\String\u;

/**
 * Reads the official releases of the light novels from RanobeDB (https://ranobedb.org), an open database: public and
 * read-only API, for non-commercial use, data under the Open Database License. It asks for at most 60 requests a
 * minute, so the requests of one process are a second apart.
 */
class RanobeDbClient
{
    private const string API = 'https://ranobedb.org/api/v0';
    /** Language of the releases */
    private const string LANGUAGE = 'en';
    private const int TIMEOUT = 15;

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
            foreach (['title', 'romaji', 'title_orig', 'romaji_orig'] as $field) {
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
     * The main volumes of a series that have an English release, also a future one, in order. Null when there is no
     * such series.
     *
     * @return list<array{title: string, date: int}>|null `date` as RanobeDB writes it: 20261226, with 99 for a day or a
     *                                                    month not known yet
     *
     * @throws ExceptionInterface
     */
    public function getVolumes(int $series): ?array
    {
        $data = $this->get('/series/' . $series);
        if ($data === null) {
            return null;
        }
        $books = array_filter(
            ($data['series'] ?? $data)['books'] ?? [],
            static fn (array $book): bool => $book['book_type'] === 'main' && isset($book['c_release_dates'][self::LANGUAGE]),
        );
        usort($books, static fn (array $a, array $b): int => $a['sort_order'] <=> $b['sort_order']);

        return array_map(static fn (array $book): array => [
            'title' => (string) $book['title'],
            'date' => (int) $book['c_release_dates'][self::LANGUAGE],
        ], $books);
    }

    /**
     * Lower case, without accents, apostrophes and punctuation: "I’m in Love…" and "I'm in Love…" are the same title.
     */
    public static function normalize(string $title): string
    {
        return u($title)->ascii()->lower()->replace("'", '')->replaceMatches('/[^a-z0-9]+/', ' ')->trim()->toString();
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
