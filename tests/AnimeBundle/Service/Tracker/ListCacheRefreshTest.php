<?php

namespace App\Tests\AnimeBundle\Service\Tracker;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Model\ListAnimeAiringStatus;
use App\AnimeBundle\Model\ListAnimeStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The cached anime lists read from the answers of the two trackers: what the site keeps of each entry, with the real
 * serializer and object mapper. MangaListRefreshCommandTest does the same for the manga.
 */
class ListCacheRefreshTest extends KernelTestCase
{
    use TrackerAnswerTrait;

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
}
