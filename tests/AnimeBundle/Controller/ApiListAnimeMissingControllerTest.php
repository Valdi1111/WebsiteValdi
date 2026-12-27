<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Entity\ListAnime;
use App\AnimeBundle\Entity\SavedAnimeSettings;
use App\AnimeBundle\Model\ListAnimeStatus;
use App\AnimeBundle\Model\SeasonGaps\MissingEpisodes;
use App\AnimeBundle\Model\SeasonGaps\MissingReason;
use App\AnimeBundle\Model\SeasonGaps\SeasonGapsReport;
use App\AnimeBundle\Repository\ListAnimeRepository;
use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Service\AnimeStorage;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\SeasonFolderDetails;
use App\AnimeBundle\Service\SeasonGaps;
use App\CoreBundle\Model\StandardTable\TableConfiguration;
use App\CoreBundle\Model\StandardTable\TableParameters;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\Exception\InvalidParameterException;

/**
 * The missing episodes in the anime list: the column and the filter of the table, and the ones of one anime for its
 * detail, only for the list statuses that are downloaded automatically.
 */
class ApiListAnimeMissingControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string TABLE = '/api/myanimelist/list-anime/table';

    /** @var array<string, ?list<int>> the ids each query of the table is limited to (null: no limit) */
    private array $limits = [];
    /** @var list<string> the statuses the gaps were asked for */
    private array $statuses = [];
    private bool $readDisk = false;

    public function testTheTableHasTheMissingEpisodesOfEachAnime(): void
    {
        $client = $this->client();

        $client->request('GET', self::url('anime.domain_name', self::TABLE));

        self::assertResponseIsSuccessful();
        self::assertSame([
            ['id' => 1, 'missing' => ['count' => 2, 'episodes' => '1-2', 'own' => 2, 'disk_read' => true]],
            // Only episodes that may not be out
            ['id' => 2, 'missing' => ['count' => 0, 'episodes' => '', 'own' => 0, 'disk_read' => true]],
            // Not downloaded automatically
            ['id' => 3, 'missing' => null],
        ], self::jsonResponse($client)['rows']);
        self::assertSame(['rows' => null, 'count' => null, 'total_count' => null], $this->limits);
        self::assertSame(['watching', 'plan_to_watch'], $this->statuses);
        self::assertFalse($this->readDisk);
    }

    public function testTheMissingFilterBecomesTheIdsOfTheAnimeWithHoles(): void
    {
        $client = $this->client();

        $client->request('GET', self::url('anime.domain_name', self::TABLE), ['filters' => ['missing' => [['operator' => 'in', 'value' => ['missing']]]]]);

        self::assertResponseIsSuccessful();
        self::assertSame(['rows' => [1], 'count' => [1], 'total_count' => null], $this->limits);
        self::assertFalse($this->readDisk);
    }

    public function testTheNotOnDiskFilterReadsTheFiles(): void
    {
        $client = $this->client();

        // With both options, the files are looked at
        foreach ([['not_on_disk'], ['missing', 'not_on_disk']] as $value) {
            $this->readDisk = false;
            $client->request('GET', self::url('anime.domain_name', self::TABLE), ['filters' => ['missing' => [['operator' => 'in', 'value' => $value]]]]);

            self::assertResponseIsSuccessful();
            self::assertTrue($this->readDisk);
            self::assertSame(['rows' => [1], 'count' => [1], 'total_count' => null], $this->limits);
        }
    }

    public function testWrongParametersOfTheTableAreRefused(): void
    {
        $client = $this->client();

        foreach ([['pagination' => ['pageSize' => 1000]], ['filters' => ['title' => 'abc']]] as $query) {
            $client->request('GET', self::url('anime.domain_name', self::TABLE), $query);

            self::assertResponseStatusCodeSame(400);
        }
    }

    public function testOnlyTheListOfATrackerIsRefreshed(): void
    {
        $router = static::getContainer()->get('router');
        $path = static fn (string $tracker): string => $router->generate('anime_api_tracker_list_anime_refresh', ['tracker' => $tracker]);

        self::assertSame('/api/anilist/list-anime/refresh', parse_url($path('anilist'), \PHP_URL_PATH));
        $this->expectException(InvalidParameterException::class);
        $path('anilist --tracker=all');
    }

    public function testTheMissingEpisodesOfOneAnime(): void
    {
        $client = $this->client();

        $client->request('GET', self::url('anime.domain_name', '/api/myanimelist/anime/1/missing-episodes'));

        self::assertResponseIsSuccessful();
        self::assertSame('1-2', self::jsonResponse($client)['missing']['episodes']);

        // Completed in the list, and not in the list
        foreach ([3, 404] as $id) {
            $client->request('GET', self::url('anime.domain_name', "/api/myanimelist/anime/$id/missing-episodes"));
            self::assertResponseIsSuccessful();
            self::assertSame(['missing' => null], self::jsonResponse($client));
        }
    }

    private function client(): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $reports = [
            1 => new SeasonGapsReport(diskRead: true, rows: [new MissingEpisodes([1, 2], MissingReason::never_downloaded, 1)]),
            2 => new SeasonGapsReport(diskRead: true, rows: [new MissingEpisodes([1, 2], MissingReason::not_out, 2)]),
        ];
        $gaps = $this->createStub(SeasonGaps::class);
        $gaps->method('forList')->willReturnCallback(function (string $tracker, array $statuses, bool $readDisk = false) use ($reports): array {
            $this->readDisk = $readDisk;
            $this->statuses = array_map(static fn(ListAnimeStatus $status): string => $status->value, $statuses);

            return $reports;
        });
        static::getContainer()->set(SeasonGaps::class, $gaps);
        $details = $this->createStub(SeasonFolderDetails::class);
        $details->method('animeGaps')->willReturn($reports[1]);
        static::getContainer()->set(SeasonFolderDetails::class, $details);

        $limit = function (TableConfiguration $config): ?array {
            $qb = new QueryBuilder($this->createStub(EntityManagerInterface::class));
            ($config->getQueryModifier())($qb, 'e');
            self::assertSame('myanimelist', $qb->getParameter('fixedTracker')?->getValue());

            return $qb->getParameter('missingIds')?->getValue();
        };
        $repository = $this->createStub(ListAnimeRepository::class);
        $repository->method('findOneBy')->willReturnCallback(static fn(array $criteria): ?ListAnime => $criteria['id'] === 404 ? null
            : new ListAnime()->setId($criteria['id'])->setTracker($criteria['tracker'])->setStatus($criteria['id'] === 3 ? ListAnimeStatus::completed : ListAnimeStatus::watching));
        $repository->method('getTableRows')->willReturnCallback(function (TableParameters $params, TableConfiguration $config) use ($limit): array {
            self::assertArrayNotHasKey('missing', $params->getFilters(), 'not a column of the query');
            $this->limits['rows'] = $limit($config);

            return array_map(static fn(int $id): array => ($config->getRowTransformer())(['id' => $id], null), [1, 2, 3]);
        });
        $repository->method('getTableCount')->willReturnCallback(function (TableParameters $params, TableConfiguration $config) use ($limit): int {
            $this->limits['count'] = $limit($config);

            return 3;
        });
        $repository->method('getTableUnfilteredCount')->willReturnCallback(function (TableConfiguration $config) use ($limit): int {
            $this->limits['total_count'] = $limit($config);

            return 3;
        });
        static::getContainer()->set(ListAnimeRepository::class, $repository);
        $settings = $this->createStub(SavedAnimeSettingsRepository::class);
        $settings->method('get')->willReturn(new SavedAnimeSettings());
        static::getContainer()->set(SavedAnimeSettingsRepository::class, $settings);
        // The test environment has no library folder
        static::getContainer()->set(AnimeStorage::class, new AnimeStorage(new LibraryRoots(sys_get_temp_dir() . '/anime-api-test')));
        $this->logIn($client, $this->createUser(['ROLE_USER_ANIME']));

        return $client;
    }
}
