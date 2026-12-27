<?php

namespace App\MangaBundle\Service\Release;

use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the English volumes of the manga from MangaBaka (https://mangabaka.org): public and read-only API, data under
 * CC BY-NC-SA 4.0, for personal use and with a visible credit. It allows 180 requests a minute, so the requests of one
 * process are a second apart. Its CDN keeps an answer for up to 7 days.
 *
 * Its endpoint of the volumes is in beta: an answer with another shape is an error, never "no volumes".
 */
class MangaBakaClient
{
    private const array SOURCES = [
        MyAnimeListTracker::TRACKER_NAME => 'my-anime-list',
        AniListTracker::TRACKER_NAME => 'anilist',
    ];
    private const string LANGUAGE = 'en';
    private const string EDITION = 'Standard Edition';
    /** The most rows it gives in one page */
    private const int LIMIT = 50;

    private bool $asked = false;

    public function __construct(
        #[Target('manga.mangabaka.client')]
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface      $clock,
    ) {
    }

    /**
     * The series with this id on a tracker, null when MangaBaka has none. Its search by title is not used: the first
     * result can be another series.
     *
     * @throws ExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function findSeries(string $tracker, int $id): ?int
    {
        $answer = $this->get(sprintf('/v1/source/%s/%d', self::SOURCES[$tracker], $id));
        if ($answer === null) {
            return null;
        }
        $series = $answer['data']['series'] ?? throw self::unexpected();
        if ($series === []) {
            return null;
        }
        $first = array_find($series, static fn (array $item): bool => ($item['state'] ?? null) === 'active') ?? $series[0];

        return $first['merged_with'] ?? $first['id'] ?? throw self::unexpected();
    }

    /**
     * The volumes of the standard edition in English, also the announced ones, by number. The paper and the digital
     * volume are two rows: the first date counts. A volume without a date is left out.
     *
     * @return list<array{number: float, date: string}> `date` is "2021-11-09"
     *
     * @throws ExceptionInterface
     * @throws \UnexpectedValueException
     */
    public function getVolumes(int $series): array
    {
        $dates = [];
        $page = 1;
        do {
            $answer = $this->get(sprintf('/v1/series/%d/works', $series), ['limit' => self::LIMIT, 'page' => $page]) ?? ['data' => [], 'pagination' => []];
            foreach ($answer['data'] ?? throw self::unexpected() as $work) {
                if (self::isVolume($work) && $work['sequence_numeric'] !== null && $work['release_date'] !== null) {
                    $number = (string) $work['sequence_numeric'];
                    $dates[$number] = min($dates[$number] ?? $work['release_date'], $work['release_date']);
                }
            }
            ++$page;
        } while (($answer['pagination'] ?? throw self::unexpected())['next'] ?? null);
        ksort($dates, SORT_NUMERIC);

        $volumes = [];
        foreach ($dates as $number => $date) {
            $volumes[] = ['number' => (float) $number, 'date' => $date];
        }

        return $volumes;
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

    private static function unexpected(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('MangaBaka answered in a shape that is not known.');
    }

    /**
     * @param array<string, int> $query
     *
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
        $response = $this->httpClient->request('GET', $path, ['query' => $query]);

        return $response->getStatusCode() === 404 ? null : $response->toArray();
    }
}
