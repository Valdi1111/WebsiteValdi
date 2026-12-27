<?php

namespace App\Tests\AnimeBundle\Service\Tracker;

use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\AnimeTrackerInterface;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * The trackers with a given answer instead of their API, for a KernelTestCase: the anime lists and the manga lists.
 */
trait TrackerAnswerTrait
{
    /** What the last request asked for: the URL (MyAnimeList) or the query (AniList) */
    private string $asked = '';

    /** @var list<object> the entries of the list as they are saved */
    private array $saved = [];

    /**
     * @param list<array<string, mixed>> $data
     */
    private function myAnimeList(array $data): AnimeTrackerInterface
    {
        return $this->tracker(MyAnimeListTracker::class, ['data' => $data, 'paging' => []]);
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function aniList(array $entries): AnimeTrackerInterface
    {
        return $this->tracker(AniListTracker::class, ['data' => ['MediaListCollection' => ['lists' => [['entries' => $entries]]]]]);
    }

    /**
     * @param class-string<AnimeTrackerInterface> $class
     */
    private function tracker(string $class, array $answer): AnimeTrackerInterface
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use ($answer): MockResponse {
            $this->asked = $method === 'POST' ? json_decode($options['body'], true)['query'] : $url;

            return new MockResponse(json_encode($answer));
        }, 'https://tracker.test');

        // The old entries are deleted with a query, the new ones are persisted: nothing reaches a database
        $query = $this->createStub(Query::class);
        $query->method('execute')->willReturn(0);
        $builder = $this->createStub(QueryBuilder::class);
        foreach (['delete', 'where', 'setParameter'] as $method) {
            $builder->method($method)->willReturnSelf();
        }
        $builder->method('getQuery')->willReturn($query);
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('createQueryBuilder')->willReturn($builder);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($repository);
        $entityManager->method('persist')->willReturnCallback(function (object $entry): void {
            $this->saved[] = $entry;
        });
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn(callable $work): mixed => $work($entityManager));

        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('trackerUser')->willReturn('user');

        return new $class(new NullLogger(), $entityManager, $this->createStub(ListAnimeRepository::class),
            $client, static::getContainer()->get(DenormalizerInterface::class), static::getContainer()->get(ObjectMapperInterface::class), $settings);
    }
}
