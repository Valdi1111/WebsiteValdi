<?php

namespace App\Tests\ElementagamesBundle\Controller;

use App\CoreBundle\Doctrine\WallClockDateTimeImmutableType;
use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Controller\ApiGameProfilePullsController;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Message\Profile\ImportPullsBackupMessage;
use App\ElementagamesBundle\Repository\ElementagamesPullRepository;
use App\ElementagamesBundle\Service\Pull\Importer\SilverPalaceHistoryExportImporter;
use App\ElementagamesBundle\Service\Pull\PullBackupImporterManager;
use App\ElementagamesBundle\Service\Pull\PullBackupImportService;
use App\ElementagamesBundle\Service\Pull\PullOperationTracker;
use App\ElementagamesBundle\Service\Pull\SilverPalacePullStatsCalculator;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use App\Tests\CoreBundle\Mercure\MercureCookieDoubleTrait;
use App\Tests\ElementagamesBundle\Fixtures\SilverPalaceExportFixture as Fixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Pull endpoints called directly (MapEntity needs the database, the suite has none); access control is covered by
 * GameAccountOwnerRoutesTest, the card action by PullCardActionsTest.
 */
class ApiGameProfilePullsControllerTest extends TestCase
{
    use MercureCookieDoubleTrait;

    private string $projectDir;
    private PullOperationTracker $tracker;
    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/valdi_sp_ctrl_test_' . bin2hex(random_bytes(6));
        mkdir($this->projectDir, 0775, true);
        $this->tracker = new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test');
    }

    protected function tearDown(): void
    {
        Fixture::removeDirectory($this->projectDir);
    }

    /**
     * @return array{User, ElementagamesAccount, ElementagamesGameProfile}
     */
    private static function createOwner(): array
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);
        $account = (new ElementagamesAccount())->setUser($user);
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, 7);
        $profile = (new ElementagamesGameProfile())
            ->setGameId(SilverPalaceService::GAME_ID)
            ->setGameUid(Fixture::ROLE_ID)
            ->setServerId(Fixture::WORLD_ID)
            ->setNickname('Silverette');
        (new \ReflectionProperty(ElementagamesGameProfile::class, 'id'))->setValue($profile, 5);
        $account->addGameProfile($profile);

        return [$user, $account, $profile];
    }

    private function createController(): ApiGameProfilePullsController
    {
        $game = new SilverPalaceService(new NullLogger());
        $controller = new ApiGameProfilePullsController(
            new ServiceLocator([(string) SilverPalaceService::GAME_ID => static fn (): SilverPalaceService => $game]),
            $this->projectDir,
        );

        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(static fn (mixed $data): string => json_encode($data, JSON_THROW_ON_ERROR));
        $container = new Container();
        $container->set('serializer', $serializer);
        $controller->setContainer($container);

        return $controller;
    }

    private static function importer(): SilverPalaceHistoryExportImporter
    {
        return new SilverPalaceHistoryExportImporter(new SilverPalaceService(new NullLogger()));
    }

    /**
     * An upload as the shared import modal sends it for a single-file importer: one "file" field.
     *
     * @param array<string, mixed>|string $export
     */
    private function uploadRequest(array|string $export, string $name = 'SilverPalace_978000123456.json', string $field = 'file'): Request
    {
        $source = Fixture::write($this->projectDir . '/uploads', $export, $name);
        $file = new UploadedFile($source, $name, 'application/json', null, true);

        return new Request([], ['importer' => 'silver_palace_exporter'], [], [], [$field => $field === 'files' ? [$file, $file] : $file]);
    }

    private function import(Request $request, ?ElementagamesAccount $requestAccount = null): Response
    {
        [$user, $account, $profile] = self::createOwner();
        $importer = self::importer();
        $manager = new PullBackupImporterManager([$importer]);
        $importService = new PullBackupImportService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ElementagamesPullRepository::class),
            $manager,
            new LockFactory(new InMemoryStore()),
            new MockClock(),
            new NullLogger(),
        );
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        return $this->createController()->apiGameProfilePullsImportBackup($request, $user, $requestAccount ?? $account, $profile, $manager, $importService, $this->tracker, $bus);
    }

    /**
     * @return list<string>
     */
    private function tempFiles(): array
    {
        return glob($this->projectDir . '/var/tmp/elementagames_pull_imports/*') ?: [];
    }

    private static function export(array $header = []): array
    {
        return Fixture::export([
            '1001' => Fixture::banner([Fixture::record('2026-12-10 20:00:05', 'Sylvie', 3), ...Fixture::tenPull('2026-12-10 20:00:00', 'Ten')]),
            '4001' => Fixture::banner([Fixture::record('2026-11-02 18:30:00', 'Debut star', 3, 'Debut Performance')], 'Debut Performance'),
        ], $header);
    }

    public function testASingleFileUploadIsQueuedWithItsBanners(): void
    {
        $response = $this->import($this->uploadRequest(self::export()));

        self::assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode());
        $operation = json_decode((string) $response->getContent(), true)['operation'];
        self::assertSame(12, $operation['total']);
        self::assertSame(['1001', '4001'], array_map('strval', array_keys($operation['banners'])));
        self::assertSame('Standard Repertoire', $operation['banners']['1001']['name']);
        self::assertSame('Debut Performance', $operation['banners']['4001']['name']);

        self::assertCount(1, $this->dispatched);
        $message = $this->dispatched[0];
        self::assertInstanceOf(ImportPullsBackupMessage::class, $message);
        self::assertSame(5, $message->getGameProfileId());
        self::assertSame('silver_palace_exporter', $message->getImporterKey());
        self::assertSame($this->tempFiles(), $message->getFilePaths());
        self::assertStringEndsWith('.json', $message->getFilePaths()[0]);
        self::assertStringNotContainsString('SilverPalace_', $message->getFilePaths()[0], 'Server-generated file name');
        self::assertTrue($this->tracker->hasActiveBackupImport(5));
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, string}>
     */
    public static function refusedUploads(): iterable
    {
        yield 'another role' => [self::export(['role_id' => '978999999999']), 'This export belongs to another role'];
        yield 'another server' => [self::export(['world_id' => '976']), 'This export belongs to another server (world id 976, this profile is on 978).'];
        yield 'another format' => [['format' => 'nte-history-export'], 'This is not a silver-palace-exporter file'];
        yield 'another version' => [self::export(['format_version' => 3]), 'Unsupported silver-palace-exporter format version "3": only version 2 is supported.'];
    }

    /**
     * @param array<string, mixed>|string $export
     */
    #[DataProvider('refusedUploads')]
    public function testARefusedFileIsNotQueuedAndNotKept(array|string $export, string $message): void
    {
        try {
            $this->import($this->uploadRequest($export));
            self::fail('The upload must be refused.');
        } catch (BadRequestHttpException $e) {
            self::assertStringContainsString('SilverPalace_978000123456.json: ' . $message, $e->getMessage());
        }

        self::assertSame([], $this->dispatched);
        self::assertSame([], $this->tempFiles());
        self::assertFalse($this->tracker->hasActiveBackupImport(5));
    }

    public function testOnlyOneJsonFileIsAccepted(): void
    {
        try {
            $this->import($this->uploadRequest(self::export(), field: 'files'));
            self::fail('Two files must be refused.');
        } catch (BadRequestHttpException $e) {
            self::assertSame('Please upload one export file.', $e->getMessage());
        }

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Unsupported file extension ".txt". Expected: .json.');
        $this->import($this->uploadRequest(self::export(), 'export.txt'));
    }

    public function testAnUnknownImporterIsRefused(): void
    {
        $request = $this->uploadRequest(self::export());
        $request->request->set('importer', 'nte_exporter');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('Importer "nte_exporter" is not supported for Silver Palace.');
        $this->import($request);
    }

    public function testASecondImportWaitsForTheFirstOne(): void
    {
        $this->import($this->uploadRequest(self::export()));

        $this->expectException(ConflictHttpException::class);
        $this->import($this->uploadRequest(self::export()));
    }

    public function testAProfileOfAnotherAccountIsNotFound(): void
    {
        $other = (new ElementagamesAccount())->setUser(new User());
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($other, 8);

        $this->expectException(NotFoundHttpException::class);
        $this->import($this->uploadRequest(self::export()), $other);
    }

    public function testTheOperationOfAnotherProfileIsNotFound(): void
    {
        [, $account, $profile] = self::createOwner();
        $operation = $this->tracker->startBackupImport(6, 1, 'silver_palace_exporter', 'silver-palace-exporter (JSON)', 1);
        $own = $this->tracker->startBackupImport(5, 1, 'silver_palace_exporter', 'silver-palace-exporter (JSON)', 1);
        $controller = $this->createController();

        $response = $controller->apiGameProfilePullsOperationStatus($account, $profile, $own['id'], $this->tracker);
        self::assertSame($own['id'], json_decode((string) $response->getContent(), true)['operation']['id']);

        $this->expectException(NotFoundHttpException::class);
        $controller->apiGameProfilePullsOperationStatus($account, $profile, $operation['id'], $this->tracker);
    }

    /**
     * A repository double over fixed rows of pools 1001 and 2001 (a pool without configuration).
     */
    private function createRepository(): ElementagamesPullRepository
    {
        $row = static fn (int $id, string $poolId, string $pulledAt, int $level, string $name, string $bannerName): array => [
            'id' => $id,
            'poolId' => $poolId,
            'bannerName' => $bannerName,
            'pulledAt' => WallClockDateTimeImmutableType::fromString($pulledAt),
            'groupPosition' => 0,
            'itemName' => $name,
            'itemType' => 'Character',
            'level' => $level,
            'rarity' => SilverPalaceService::rarityForLevel($level),
            'isUp' => SilverPalaceService::isUpForLevel($level),
            'origin' => PullOrigin::Recorded,
        ];
        $rows = [
            '1001' => [$row(1, '1001', '2026-11-01 10:00:00', 0, 'Blue', 'Standard Repertoire'), $row(2, '1001', '2026-11-01 10:01:00', 3, 'Sylvie', 'Standard Repertoire')],
            '2001' => [$row(3, '2001', '2026-12-01 10:00:00', 4, 'Featured', 'Limited Repertoire'), $row(4, '2001', '2026-12-01 10:01:00', 1, 'Purple', 'Limited Repertoire')],
        ];

        $repository = $this->createStub(ElementagamesPullRepository::class);
        $repository->method('findPoolNames')->willReturn([1001 => 'Standard Repertoire', 2001 => 'Limited Repertoire']);
        $repository->method('findBannerRows')->willReturnCallback(static fn (ElementagamesGameProfile $profile, string $poolId): array => $rows[$poolId] ?? []);

        return $repository;
    }

    /**
     * The icon pipeline looks the item up by its name: the game rows have no item id.
     */
    private function createIconUrlBuilder(): PullItemIconUrlBuilder
    {
        $iconUrlBuilder = $this->createStub(PullItemIconUrlBuilder::class);
        $iconUrlBuilder->method('enrichPullRows')->willReturnCallback(static fn (string|object $gameService, array $rows): array => array_map(
            static fn (array $row): array => $row + ['icon_url' => '/icons/' . $row['name'] . '.webp'],
            $rows,
        ));

        return $iconUrlBuilder;
    }

    public function testTheOverviewListsTheKnownAndTheStoredBanners(): void
    {
        [, $account, $profile] = self::createOwner();
        $request = new Request();

        $response = $this->createController()->apiGameProfilePullsOverview(
            $request,
            $account,
            $profile,
            $this->createRepository(),
            new SilverPalacePullStatsCalculator(),
            new PullBackupImporterManager([self::importer()]),
            $this->tracker,
            $this->mercureCookie('https://games.test/elementagames/users/1/pulls/progress'),
            $this->createIconUrlBuilder(),
        );
        $data = json_decode((string) $response->getContent(), true);

        self::assertTrue($request->attributes->get(self::MERCURE_COOKIE_SET), 'The overview sets the Mercure cookie');
        self::assertSame('https://games.test/elementagames/users/1/pulls/progress', $data['mercure_topic']);
        // The four tabs of the game's records, with or without pulls (Debut Performance only once it has pulls)
        self::assertSame(['1001', '1002', '2001', '3001'], array_column($data['banners'], 'key'));
        self::assertSame(['Standard Repertoire', 'Standard Monologue', 'Limited-Time Repertoire', 'Limited-Time Monologue'], array_column($data['banners'], 'name'));
        self::assertSame([80, 80, 100, 80], array_column($data['banners'], 's_max_pity'));
        self::assertSame([2, 0, 2, 0], array_column($data['banners'], 'total_pulls'));
        self::assertSame(4, $data['total_pulls']);
        self::assertSame([['month' => '2026-11', 'total' => 2, 's_count' => 1, 'a_count' => 0], ['month' => '2026-12', 'total' => 2, 's_count' => 1, 'a_count' => 1]], $data['monthly_timeline']);
        self::assertSame('silver_palace_exporter', $data['available_backup_importers'][0]['key']);
        self::assertFalse($data['available_backup_importers'][0]['multiple'], 'The modal sends one "file"');
        self::assertNull($data['active_operation']);
        self::assertTrue($data['banners'][2]['recent_s_pulls'][0]['is_up']);
        self::assertSame('/icons/Featured.webp', $data['banners'][2]['recent_s_pulls'][0]['icon_url']);
        self::assertSame('/icons/Featured.webp', $data['banners'][2]['oldest_s']['icon_url']);
        self::assertNull($data['banners'][1]['oldest_s']);
    }

    public function testTheListPagesTheRowsOfOneBanner(): void
    {
        [, $account, $profile] = self::createOwner();
        $controller = $this->createController();

        $response = $controller->apiGameProfilePullsList(new Request(['banner' => '2001', 'rarities' => '5,4', 'limit' => '5']), $account, $profile, $this->createRepository(), new SilverPalacePullStatsCalculator(), $this->createIconUrlBuilder());
        $data = json_decode((string) $response->getContent(), true);

        self::assertSame('2001', $data['banner']['key']);
        self::assertSame(2, $data['total']);
        self::assertSame(['Purple', 'Featured'], array_column($data['items'], 'name'));
        self::assertSame([false, true], array_column($data['items'], 'is_up'));
        self::assertSame(['/icons/Purple.webp', '/icons/Featured.webp'], array_column($data['items'], 'icon_url'));
        self::assertSame('/icons/Featured.webp', $data['banner']['recent_s_pulls'][0]['icon_url']);
        self::assertSame('Revelations', $data['banner']['pull_label']);

        // The first banner without a key
        $first = json_decode((string) $controller->apiGameProfilePullsList(new Request(), $account, $profile, $this->createRepository(), new SilverPalacePullStatsCalculator(), $this->createIconUrlBuilder())->getContent(), true);
        self::assertSame('1001', $first['banner']['key']);
        self::assertSame(['Sylvie', 'Blue'], array_column($first['items'], 'name'));

        $this->expectExceptionObject(new BadRequestHttpException('Unknown banner "nope".'));
        $controller->apiGameProfilePullsList(new Request(['banner' => 'nope']), $account, $profile, $this->createRepository(), new SilverPalacePullStatsCalculator(), $this->createIconUrlBuilder());
    }
}
