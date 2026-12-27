<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SeasonFolder;
use App\AnimeBundle\Model\Tracker\SeasonOneSuggestion;
use App\AnimeBundle\Model\Tracker\TrackerAnimeEntry;
use App\AnimeBundle\Model\Tracker\TrackerAnimeNode;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\ListMangaRepository;
use App\AnimeBundle\Repository\SeasonFolderRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\AnimeTrackerLocator;
use App\AnimeBundle\Service\SeasonOneResolver;
use App\AnimeBundle\Service\Tracker\AniListTracker;
use App\AnimeBundle\Service\Tracker\AnimeTrackerInterface;
use App\AnimeBundle\Service\Tracker\MyAnimeListTracker;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\ObjectMapper\ObjectMapperInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * Season 1 of a series for its ".plexmatch", on answers recorded from the real MyAnimeList and AniList APIs
 * (Made in Abyss: season 2's only prequel is a movie, whose prequels are the TV series and another movie).
 */
class SeasonOneResolverTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../Fixtures/tracker/';

    /** @var list<SeasonFolder> */
    private array $associations = [];
    /** @var list<string> requested URLs */
    private array $requests = [];

    public function testMyAnimeListWalksThroughTheMovieToTheTvSeries(): void
    {
        $suggestion = $this->resolver()->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 2');

        self::assertSame(34599, $suggestion->getChosenId());
        self::assertSame('Made in Abyss', $suggestion->getTitle());
        self::assertSame(SeasonOneSuggestion::SOURCE_CHAIN, $suggestion->getSource());
        self::assertNull($suggestion->getError());
        $ids = array_map(fn(TrackerAnimeNode $n) => $n->getId(), $suggestion->getChain());
        sort($ids);
        self::assertSame([34599, 36862, 37514, 37515, 41084], $ids);
    }

    public function testMyAnimeListAsksForTheRelatedFieldsInOneCall(): void
    {
        $this->resolver()->resolve('myanimelist', 34599, '/Made in Abyss/Stagione 1');

        self::assertCount(1, $this->requests);
        self::assertStringContainsString('fields=id%2Ctitle%2Cmedia_type%2Cstart_date%2Crelated_anime%7Bmedia_type%2Cstart_date%7D', $this->requests[0]);
    }

    public function testAniListFollowsPrequelsAndParents(): void
    {
        $suggestion = $this->resolver()->resolve('anilist', 114745, '/Made in Abyss/Stagione 2');

        self::assertSame(97986, $suggestion->getChosenId());
        self::assertSame('Made in Abyss', $suggestion->getTitle());
    }

    public function testTheChainAloneIsTheCachedWalk(): void
    {
        // The season folder suggestions read the chain without a folder; resolve() then finds it in the cache
        $resolver = $this->resolver();

        [$chain, $error] = $resolver->chain('myanimelist', 41084);
        $requests = count($this->requests);
        $resolver->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 2');

        self::assertNull($error);
        $ids = array_keys($chain);
        sort($ids);
        self::assertSame([34599, 36862, 37514, 37515, 41084], $ids);
        self::assertCount($requests, $this->requests, 'the walk is not done twice');
    }

    public function testTheUsersOwnSeasonOneWins(): void
    {
        // The user mapped another anime as "Stagione 1" of this series folder
        $this->associations = [new SeasonFolder()->setId(37514)->setTracker('myanimelist')->setFolder('/Made in Abyss/Stagione 1')];

        $suggestion = $this->resolver()->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 2');

        self::assertSame(37514, $suggestion->getChosenId());
        self::assertSame(SeasonOneSuggestion::SOURCE_ASSOCIATION, $suggestion->getSource());
        self::assertSame('Made in Abyss Movie 1: Tabidachi no Yoake', $suggestion->getTitle());
    }

    /**
     * Parts 1 and 2 both in "Stagione 1" (part 2 with offset 12): season 1 is the part that starts from episode 1,
     * whatever order the database answers in.
     */
    public function testASharedSeasonOneFolderPicksTheLowestOffset(): void
    {
        $this->associations = [
            new SeasonFolder()->setId(41084)->setTracker('myanimelist')->setFolder('/Made in Abyss/Stagione 1')->setEpisodeOffset(12),
            new SeasonFolder()->setId(37514)->setTracker('myanimelist')->setFolder('/Made in Abyss/Stagione 1')->setEpisodeOffset(0),
        ];

        $suggestion = $this->resolver()->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 2');

        self::assertSame(37514, $suggestion->getChosenId());
        self::assertSame(SeasonOneSuggestion::SOURCE_ASSOCIATION, $suggestion->getSource());
    }

    /**
     * Season 1 was never associated, and "Stagione 1" holds only later parts (season 2 with offset 12, season 3 being
     * moved there with offset 24): none of them is season 1, the tracker chain decides.
     */
    public function testASeasonOneFolderWithOnlyLaterPartsFallsBackToTheChain(): void
    {
        $this->associations = [
            new SeasonFolder()->setId(41084)->setTracker('myanimelist')->setFolder('/Made in Abyss/Stagione 1')->setEpisodeOffset(12),
        ];

        $suggestion = $this->resolver()->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 1');

        self::assertSame(34599, $suggestion->getChosenId());
        self::assertSame('Made in Abyss', $suggestion->getTitle());
        self::assertSame(SeasonOneSuggestion::SOURCE_CHAIN, $suggestion->getSource());
    }

    public function testTheCachedListTitleIsPreferred(): void
    {
        $cached = new ListAnime()->setId(34599)->setTracker('myanimelist')->setTitle('Made in Abyss (list title)');

        $suggestion = $this->resolver(cached: $cached)->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 2');

        self::assertSame('Made in Abyss (list title)', $suggestion->getTitle());
    }

    public function testOnaWhenTheChainHasNoTvSeries(): void
    {
        $tracker = $this->createStub(AnimeTrackerInterface::class);
        $tracker->method('fetchAnimeEntry')->willReturnCallback(fn(int $id) => match ($id) {
            2 => new TrackerAnimeEntry($this->node(2, 'ona', '2022-01-01'), [['type' => 'prequel', 'node' => $this->node(1, 'ona', '2020-01-01')]]),
            1 => new TrackerAnimeEntry($this->node(1, 'ona', '2020-01-01'), [['type' => 'prequel', 'node' => $this->node(0, 'movie', '2019-01-01')]]),
            0 => new TrackerAnimeEntry($this->node(0, 'movie', '2019-01-01'), []),
        });

        $suggestion = $this->resolver(tracker: $tracker)->resolve('myanimelist', 2, '/Show/Stagione 2');

        self::assertSame(1, $suggestion->getChosenId());
    }

    public function testAnApiErrorKeepsWhatWasRead(): void
    {
        // 37514 cannot be read: the TV series is found anyway
        $suggestion = $this->resolver(failing: [37514])->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 2');

        self::assertSame(34599, $suggestion->getChosenId());
        self::assertStringContainsString('37514', $suggestion->getError());
    }

    public function testTheWalkIsCached(): void
    {
        $cache = new ArrayAdapter();
        $this->resolver(cache: $cache)->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 2');
        $calls = count($this->requests);

        $this->resolver(cache: $cache)->resolve('myanimelist', 41084, '/Made in Abyss/Stagione 2');

        self::assertSame($calls, count($this->requests));
    }

    /**
     * @param list<int> $failing anime that answer 500
     */
    private function resolver(?AnimeTrackerInterface $tracker = null, ?ListAnime $cached = null, array $failing = [], ?ArrayAdapter $cache = null): SeasonOneResolver
    {
        $seasons = $this->createStub(SeasonFolderRepository::class);
        $seasons->method('findBy')->willReturnCallback(fn(array $criteria) => array_values(array_filter(
            $this->associations,
            static fn(SeasonFolder $s) => $s->getTracker() === $criteria['tracker'] && $s->getFolder() === $criteria['folder'],
        )));
        $list = $this->createStub(ListAnimeRepository::class);
        $list->method('findOneBy')->willReturnCallback(fn(array $criteria) => $cached !== null && $cached->getId() === $criteria['id'] ? $cached : null);

        $trackers = $tracker !== null
            ? ['myanimelist' => fn() => $tracker]
            : ['myanimelist' => fn() => $this->malTracker($failing), 'anilist' => fn() => $this->aniListTracker()];

        return new SeasonOneResolver(new AnimeTrackerLocator(new ServiceLocator($trackers)), $seasons, $list, $cache ?? new ArrayAdapter());
    }

    /**
     * @param list<int> $failing
     */
    private function malTracker(array $failing): MyAnimeListTracker
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($failing): MockResponse {
            $this->requests[] = $url;
            preg_match('#/v2/anime/(\d+)#', $url, $m);
            $file = self::FIXTURES . "mal-{$m[1]}.json";
            if (in_array((int) $m[1], $failing, true) || !is_file($file)) {
                return new MockResponse('{}', ['http_code' => 500]);
            }

            return new MockResponse(file_get_contents($file));
        }, 'https://api.myanimelist.net');

        return new MyAnimeListTracker(new NullLogger(), $this->createStub(EntityManagerInterface::class), $this->createStub(ListAnimeRepository::class),
            $this->createStub(ListMangaRepository::class), $client, $this->createStub(DenormalizerInterface::class), $this->createStub(ObjectMapperInterface::class), $this->createStub(AnimeSettings::class));
    }

    private function aniListTracker(): AniListTracker
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $id = json_decode($options['body'], true)['variables']['id'];
            $file = self::FIXTURES . "anilist-$id.json";

            return is_file($file) ? new MockResponse(file_get_contents($file)) : new MockResponse('{}', ['http_code' => 404]);
        }, 'https://graphql.anilist.co');

        return new AniListTracker(new NullLogger(), $this->createStub(EntityManagerInterface::class), $this->createStub(ListAnimeRepository::class),
            $this->createStub(ListMangaRepository::class), $client, $this->createStub(DenormalizerInterface::class), $this->createStub(ObjectMapperInterface::class), $this->createStub(AnimeSettings::class));
    }

    private function node(int $id, string $format, string $date): TrackerAnimeNode
    {
        return new TrackerAnimeNode($id, "Anime $id", $format, $date, "https://myanimelist.net/anime/$id");
    }
}
