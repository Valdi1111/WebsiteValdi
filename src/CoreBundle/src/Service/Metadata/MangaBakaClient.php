<?php

namespace App\CoreBundle\Service\Metadata;

use App\CoreBundle\Exception\MetadataException;
use App\CoreBundle\Model\Metadata\CoverAddress;
use App\CoreBundle\Model\Metadata\CoverImage;
use App\CoreBundle\Model\Metadata\MetadataSeries;
use App\CoreBundle\Model\Metadata\MetadataText;
use App\CoreBundle\Model\Metadata\MetadataVolume;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the series from MangaBaka (https://mangabaka.org): public and read-only API, data under CC BY-NC-SA 4.0, for
 * personal use and with a visible credit. It allows 180 requests a minute, and 30 searches: the requests of one process
 * are a second apart, two after a search. Its CDN keeps an answer for up to 7 days.
 *
 * Its endpoint of the volumes is in beta: an answer with another shape is an error, never "no volumes".
 */
class MangaBakaClient
{
    /** The type of the novels */
    public const string NOVEL = 'novel';

    private const string LANGUAGE = 'en';
    private const string EDITION = 'Standard Edition';
    /** The most rows it gives in one page */
    private const int LIMIT = 50;
    /** A result of a search is about 30 KB */
    private const int SEARCH_LIMIT = 10;
    /**
     * For a page: an admin waits for it, and it keeps one of the few PHP-FPM processes busy. Only the worker tries again
     * and waits as long as Retry-After says
     */
    private const array PAGE_OPTIONS = ['max_retries' => 0, 'timeout' => 5, 'max_duration' => 15];
    /** The covers of the longest series are hundreds, and each page takes a second */
    private const int COVER_PAGES = 5;
    /** A series can be merged into one that was merged too */
    private const int MERGES = 3;

    private ?\DateTimeImmutable $next = null;

    public function __construct(
        #[Target('core.mangabaka.client')]
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface      $clock,
        private readonly RequestStack        $requestStack,
    ) {
    }

    /**
     * Whether an error is about the whole site: nothing more should be asked for a while.
     */
    public static function isOutOfReach(\Throwable $e): bool
    {
        return $e instanceof TransportExceptionInterface
            || ($e instanceof HttpExceptionInterface && $e->getResponse()->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS);
    }

    /**
     * The series with these words in one of their titles, the best results first. Either the novels or the other ones: a
     * title is often both a manga and the novel it comes from.
     *
     * @return list<MetadataSeries>
     *
     * @throws ExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function search(string $text, bool $novels = false): array
    {
        $answer = $this->get('/v1/series/search', ['q' => $text, $novels ? 'type' : 'type_not' => self::NOVEL, 'limit' => self::SEARCH_LIMIT], 2);
        $series = array_filter($answer['data'] ?? throw self::unexpected(), static fn (array $row): bool => ($row['state'] ?? null) === 'active' && (($row['type'] ?? null) === self::NOVEL) === $novels);

        return array_map(MetadataSeries::read(...), array_values($series));
    }

    /**
     * The novels that are this entry of AniList: one, as a rule.
     *
     * @return list<int> their ids
     *
     * @throws ExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function findByAnilist(int $id): array
    {
        $answer = $this->get('/v1/source/anilist/' . $id) ?? ['data' => ['series' => []]];
        $series = array_filter($answer['data']['series'] ?? throw self::unexpected(), static fn (array $row): bool => ($row['state'] ?? null) === 'active' && ($row['type'] ?? null) === self::NOVEL);

        return array_map(static fn (array $row): int => MetadataSeries::read($row)->id, array_values($series));
    }

    /**
     * @return MetadataSeries|null null when there is none. Of a series that was merged into another one, the other one
     *
     * @throws ExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function getSeries(int $series): ?MetadataSeries
    {
        for ($i = 0; $i <= self::MERGES; ++$i) {
            $answer = $this->get('/v1/series/' . $series);
            if ($answer === null) {
                return null;
            }
            $row = $answer['data'] ?? throw self::unexpected();
            switch ($row['state'] ?? null) {
                case 'active':
                    return MetadataSeries::read($row);
                case 'deleted':
                    return null;
                case 'merged':
                    $series = is_int($row['merged_with'] ?? null) ? $row['merged_with'] : throw self::unexpected();
                    break;
                default:
                    throw self::unexpected();
            }
        }

        throw self::unexpected();
    }

    /**
     * The volumes of the standard edition in English that have a date, also the announced ones, by number.
     *
     * @return list<array{number: float, date: string}> `date` is "2021-11-09"
     *
     * @throws ExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function getVolumes(int $series): array
    {
        return self::releases($this->getWorks($series));
    }

    /**
     * What getVolumes() gives, from the answer of getWorks().
     *
     * @param list<MetadataVolume> $volumes
     *
     * @return list<array{number: float, date: string}>
     */
    public static function releases(array $volumes): array
    {
        $dated = array_filter($volumes, static fn (MetadataVolume $volume): bool => $volume->date !== null);

        return array_map(static fn (MetadataVolume $volume): array => ['number' => $volume->number, 'date' => $volume->date], array_values($dated));
    }

    /**
     * The volumes of the standard edition in English, also the announced ones, by number.
     *
     * @return list<MetadataVolume>
     *
     * @throws ExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function getWorks(int $series): array
    {
        $volumes = [];
        $page = 1;
        do {
            $answer = $this->get(sprintf('/v1/series/%d/works', $series), ['limit' => self::LIMIT, 'page' => $page]) ?? ['data' => [], 'pagination' => []];
            foreach ($answer['data'] ?? throw self::unexpected() as $work) {
                if (self::isVolume($work) && $work['sequence_numeric'] !== null) {
                    $volume = self::volume($work);
                    $volumes[(string) $volume->number] = ($volumes[(string) $volume->number] ?? $volume)->with($volume);
                }
            }
            ++$page;
        } while (($answer['pagination'] ?? throw self::unexpected())['next'] ?? null);
        ksort($volumes, SORT_NUMERIC);

        return array_values($volumes);
    }

    /**
     * The covers of the volumes in some languages, by number.
     *
     * @param list<string> $languages "en", "ja"
     *
     * @return list<array{id: int, number: ?float, index: ?string, language: string, image: string}> `image`: see
     *         CoverAddress
     *
     * @throws ExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function getCovers(int $series, array $languages): array
    {
        // It does not know the "language[]=" that the client would write
        $path = sprintf('/v1/series/%d/images?type=volume&language=%s', $series, implode('&language=', $languages));
        $covers = [];
        $page = 1;
        do {
            $answer = $this->get($path, ['limit' => self::LIMIT, 'page' => $page]) ?? ['data' => []];
            foreach ($answer['data'] ?? throw self::unexpected() as $row) {
                $image = CoverAddress::read($row['image'] ?? null);
                if ($image !== null && is_int($row['id'] ?? null)) {
                    $number = $row['index_numeric'] ?? null;
                    $covers[] = [
                        'id' => $row['id'],
                        'number' => is_numeric($number) ? (float) $number : null,
                        'index' => $row['index'] ?? null,
                        'language' => (string) ($row['language'] ?? ''),
                        'image' => $image,
                    ];
                }
            }
        } while (($answer['pagination']['next'] ?? null) !== null && ++$page <= self::COVER_PAGES);

        return $covers;
    }

    /**
     * The content of an image, larger than the largest cover of the site.
     *
     * @param string $image CoverAddress::read(): an https address of MangaBaka
     *
     * @throws ExceptionInterface
     * @throws MetadataException  when it is too large
     */
    public function download(string $image): string
    {
        $response = $this->httpClient->request('GET', CoverAddress::url($image, 720), $this->pageOptions() + [
            // Its CDN never redirects: a redirect could lead to any host
            'max_redirects' => 0,
            'buffer' => false,
            'timeout' => 15,
            'max_duration' => 60,
        ]);
        // Throws for any other status than a success
        $response->getHeaders();
        $content = '';
        foreach ($this->httpClient->stream($response) as $chunk) {
            $content .= $chunk->getContent();
            if (strlen($content) > CoverImage::MAX_BYTES) {
                $response->cancel();
                throw MetadataException::invalid(sprintf('The image of MangaBaka is larger than %d MB.', CoverImage::MAX_BYTES / 1024 / 1024));
            }
        }

        return $content;
    }

    /**
     * @return array<string, int>
     */
    private function pageOptions(): array
    {
        return $this->requestStack->getCurrentRequest() === null ? [] : self::PAGE_OPTIONS;
    }

    /**
     * @param array<string, mixed> $work
     */
    private static function isVolume(array $work): bool
    {
        // The fields the rest reads: without one of them nothing can be said of the row
        foreach (['sequence_numeric', 'release_date', 'count_type', 'collections'] as $field) {
            if (!array_key_exists($field, $work)) {
                throw self::unexpected();
            }
        }
        if (!is_numeric($work['sequence_numeric'] ?? 0) || !is_string($work['release_date'] ?? '')) {
            throw self::unexpected();
        }
        $collection = $work['collections'][0] ?? null;
        if ($collection === null) {
            return false;
        }
        if (!isset($collection['language']['iso'], $collection['type']) || !array_key_exists('edition', $collection)) {
            throw self::unexpected();
        }

        return $work['count_type'] === 'main'
            && $collection['type'] === 'volume'
            && $collection['language']['iso'] === self::LANGUAGE
            && ($collection['edition']['name'] ?? null) === self::EDITION;
    }

    /**
     * @param array<string, mixed> $work
     */
    private static function volume(array $work): MetadataVolume
    {
        $description = $work['description']['desc'] ?? null;
        $isbn = array_find($work['identifiers'] ?? [], static fn (mixed $item): bool => ($item['name'] ?? null) === 'isbn')['id'] ?? null;

        return new MetadataVolume(
            (float) $work['sequence_numeric'],
            $work['release_date'],
            MetadataText::plain(is_string($description) ? $description : null),
            is_string($isbn) && strlen($isbn) <= 20 ? $isbn : null,
        );
    }

    private static function unexpected(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('MangaBaka answered in a shape that is not known.');
    }

    /**
     * @param array<string, int|string> $query
     * @param int                       $pause seconds before the next request
     *
     * @return array<string, mixed>|null null for a 404
     *
     * @throws ExceptionInterface
     */
    private function get(string $path, array $query = [], int $pause = 1): ?array
    {
        $now = $this->clock->now();
        if ($this->next > $now) {
            $this->clock->sleep((float) $this->next->format('U.u') - (float) $now->format('U.u'));
        }
        $this->next = $this->clock->now()->modify("+$pause seconds");
        $response = $this->httpClient->request('GET', $path, ['query' => $query] + $this->pageOptions());

        return $response->getStatusCode() === 404 ? null : $response->toArray();
    }
}
