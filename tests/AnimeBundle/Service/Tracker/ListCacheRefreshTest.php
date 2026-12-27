<?php

namespace App\Tests\AnimeBundle\Service\Tracker;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\ListManga;
use App\AnimeBundle\Model\ListAnimeAiringStatus;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\ListMangaStatus;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\ListMangaRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\AnimeTrackerInterface;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * The cached lists read from the answers of the two trackers: what the site keeps of each entry, with the real
 * serializer and object mapper.
 */
class ListCacheRefreshTest extends KernelTestCase
{
    /** What the last request asked for: the URL (MyAnimeList) or the query (AniList) */
    private string $asked = '';

    public function testMyAnimeListAnime(): void
    {
        [$watching, $planned, $odd] = $this->myAnimeList([
            [
                'node' => ['id' => 52991, 'title' => 'Sousou no Frieren', 'alternative_titles' => ['en' => 'Frieren'], 'nsfw' => 'white', 'media_type' => 'tv', 'num_episodes' => 28, 'status' => 'finished_airing'],
                'list_status' => ['status' => 'watching', 'score' => 9, 'num_episodes_watched' => 12, 'is_rewatching' => false, 'updated_at' => '2026-12-01T10:00:00+00:00'],
            ],
            [
                'node' => ['id' => 59978, 'title' => 'Sousou no Frieren 2nd Season', 'num_episodes' => 0, 'status' => 'not_yet_aired'],
                'list_status' => ['status' => 'plan_to_watch', 'score' => 0, 'num_episodes_watched' => 0],
            ],
            ['node' => ['id' => 1, 'title' => 'No details', 'status' => 'something_new'], 'list_status' => ['status' => 'completed']],
        ])->refreshAnimeCache();

        self::assertInstanceOf(ListAnime::class, $watching);
        self::assertSame(ListAnimeStatus::watching, $watching->getStatus());
        self::assertSame([12, 28, 9], [$watching->getNumEpisodesWatched(), $watching->getNumEpisodes(), $watching->getScore()]);
        self::assertSame(ListAnimeAiringStatus::finished_airing, $watching->getAiringStatus());
        self::assertSame([0, null], [$planned->getNumEpisodesWatched(), $planned->getScore()], '0 means no score');
        self::assertSame(ListAnimeAiringStatus::not_yet_aired, $planned->getAiringStatus());
        self::assertSame([0, null, null], [$odd->getNumEpisodesWatched(), $odd->getScore(), $odd->getAiringStatus()]);
        self::assertStringContainsString(',status,list_status', $this->asked);
    }

    public function testMyAnimeListManga(): void
    {
        [$reading, $planned] = $this->myAnimeList([
            [
                'node' => ['id' => 121496, 'title' => 'Na Honjaman Level Up', 'media_type' => 'manhwa', 'num_volumes' => 0, 'num_chapters' => 179],
                'list_status' => ['status' => 'reading', 'score' => 9, 'num_volumes_read' => 3, 'num_chapters_read' => 110],
            ],
            [
                'node' => ['id' => 2, 'title' => 'Berserk', 'media_type' => 'manga'],
                'list_status' => ['status' => 'plan_to_read', 'score' => 0, 'num_volumes_read' => 0, 'num_chapters_read' => 0],
            ],
        ])->refreshMangaCache();

        self::assertInstanceOf(ListManga::class, $reading);
        self::assertSame(ListMangaStatus::reading, $reading->getStatus());
        self::assertSame([3, 110, 179, 9], [$reading->getNumVolumesRead(), $reading->getNumChaptersRead(), $reading->getNumChapters(), $reading->getScore()]);
        self::assertSame([0, 0, null], [$planned->getNumVolumesRead(), $planned->getNumChaptersRead(), $planned->getScore()]);
    }

    public function testAniListAnime(): void
    {
        $entry = static fn(int $id, array $entry, array $media): array => [
            'mediaId' => $id,
            'status' => 'CURRENT',
            'progress' => 0,
            'progressVolumes' => null,
            'score' => 0,
            ...$entry,
            'media' => ['id' => $id, 'title' => ['romaji' => "Anime $id", 'english' => null], 'format' => 'TV', 'episodes' => 12, 'isAdult' => false, ...$media],
        ];

        $list = $this->aniList([
            $entry(154587, ['progress' => 12, 'score' => 9], ['status' => 'FINISHED']),
            $entry(2, ['progress' => null, 'score' => null], ['status' => 'RELEASING', 'episodes' => null]),
            $entry(3, [], ['status' => 'NOT_YET_RELEASED']),
            $entry(4, [], ['status' => 'CANCELLED']),
            $entry(5, [], ['status' => 'HIATUS']),
            $entry(6, [], ['status' => null]),
        ])->refreshAnimeCache();

        self::assertSame([12, 12, 9], [$list[0]->getNumEpisodesWatched(), $list[0]->getNumEpisodes(), $list[0]->getScore()]);
        self::assertSame([0, null], [$list[1]->getNumEpisodesWatched(), $list[1]->getScore()]);
        self::assertSame([
            ListAnimeAiringStatus::finished_airing,
            ListAnimeAiringStatus::currently_airing,
            ListAnimeAiringStatus::not_yet_aired,
            ListAnimeAiringStatus::cancelled,
            ListAnimeAiringStatus::on_hiatus,
            null,
        ], array_map(static fn(ListAnime $anime): ?ListAnimeAiringStatus => $anime->getAiringStatus(), $list));
        self::assertStringContainsString('score(format: POINT_10)', $this->asked);
    }

    public function testAniListManga(): void
    {
        [$manga] = $this->aniList([[
            'mediaId' => 105398,
            'status' => 'CURRENT',
            'progress' => 110,
            'progressVolumes' => 3,
            'score' => 9,
            'media' => ['id' => 105398, 'title' => ['romaji' => 'Na Honjaman Level Up'], 'format' => 'MANGA', 'countryOfOrigin' => 'KR', 'chapters' => 179, 'volumes' => null, 'isAdult' => false],
        ]])->refreshMangaCache();

        self::assertSame([3, 110, 9], [$manga->getNumVolumesRead(), $manga->getNumChaptersRead(), $manga->getScore()]);
    }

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
        $entityManager->method('wrapInTransaction')->willReturnCallback(static fn(callable $work): mixed => $work($entityManager));

        $settings = $this->createStub(AnimeSettings::class);
        $settings->method('trackerUser')->willReturn('user');

        return new $class(new NullLogger(), $entityManager, $this->createStub(ListAnimeRepository::class), $this->createStub(ListMangaRepository::class),
            $client, static::getContainer()->get(DenormalizerInterface::class), static::getContainer()->get(ObjectMapperInterface::class), $settings);
    }
}
