<?php

namespace App\Tests\KurogamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\UserFacingHttpExceptionInterface;
use App\GamesBundle\Model\Pull\Manual\CreateManualPullRequest;
use App\GamesBundle\Model\Pull\Manual\DeclarePityRequest;
use App\GamesBundle\Model\Pull\Manual\FillerPlan;
use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Service\Pull\PullGapPlanner;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use App\KurogamesBundle\Controller\ApiGameProfilesController;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Exception\KurogamesException;
use App\KurogamesBundle\Entity\KurogamesPull;
use App\KurogamesBundle\Message\Profile\ImportConveneRecordsMessage;
use App\KurogamesBundle\Message\Profile\ImportPullsBackupMessage;
use App\KurogamesBundle\Model\Pull\ImportConveneUrlRequest;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\Pull\ConveneRecordMerger;
use App\KurogamesBundle\Service\Pull\Importer\WuwatrackerExportImporter;
use App\KurogamesBundle\Service\Pull\KurogamesPullStatsCalculator;
use App\KurogamesBundle\Service\Pull\ManualPullService;
use App\KurogamesBundle\Service\Pull\PullBackupImporterManager;
use App\KurogamesBundle\Service\Pull\PullBackupImportService;
use App\KurogamesBundle\Service\Pull\PullOperationTracker;
use App\KurogamesBundle\Service\WutheringWavesService;
use App\Tests\CoreBundle\Mercure\MercureCookieDoubleTrait;
use App\Tests\KurogamesBundle\Service\Catalog\WwCatalogFixture;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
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
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Serializer\SerializerInterface;

/**
 * Pull actions of the Kuro Games profiles controller: URL import, backup import, operation status, overview, list
 * and manual pulls.
 */
#[AllowMockObjectsWithoutExpectations]
class ApiGameProfilesPullsControllerTest extends TestCase
{
    use MercureCookieDoubleTrait;

    private const string UID = '600000001';
    private const string SERVER_ID = '6eb2a235b30d05efd77bedb5cf60999e';
    private const string RECORD_ID = 'abcdef0123456789abcdef0123456789';

    private string $projectDir;
    private PullOperationTracker $tracker;
    private MockClock $clock;
    /** @var list<object> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir().'/valdi_kuro_ctrl_test_'.bin2hex(random_bytes(6));
        mkdir($this->projectDir, 0775, true);
        $this->clock = new MockClock();
        $this->tracker = new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test', null, $this->clock);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    private function removeDirectory(string $dir): void
    {
        foreach (is_dir($dir) ? scandir($dir) ?: [] : [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            is_dir("$dir/$entry") ? $this->removeDirectory("$dir/$entry") : @unlink("$dir/$entry");
        }
        @rmdir($dir);
    }

    private static function url(string $playerId = self::UID, string $serverId = self::SERVER_ID): string
    {
        return \sprintf('https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?svr_id=%s&player_id=%s&lang=en&gacha_id=100090&gacha_type=1&svr_area=global&record_id=%s&resources_id=2201774cb7cb97d55e18c6a1e4d166ce&platform=PC', $serverId, $playerId, self::RECORD_ID);
    }

    /**
     * @return array{User, KurogamesAccount, KurogamesGameProfile}
     */
    private static function createOwner(): array
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 1);
        $account = (new KurogamesAccount())->setUser($user);
        $profile = (new KurogamesGameProfile())
            ->setGameBiz(WutheringWavesService::GAME_BIZ)
            ->setGameUid(self::UID)
            ->setRegion(WutheringWavesService::REGION_EUROPE)
            ->setServerId(self::SERVER_ID)
            ->setNickname('Rover');
        $account->addGameProfile($profile);
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, 5);

        return [$user, $account, $profile];
    }

    private function createController(): ApiGameProfilesController
    {
        $game = new WutheringWavesService(new NullLogger());
        $controller = new ApiGameProfilesController(
            $this->createStub(EntityManagerInterface::class),
            new ServiceLocator([WutheringWavesService::GAME_BIZ => static fn () => $game]),
            $this->projectDir,
        );

        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('serialize')->willReturnCallback(static fn (mixed $data): string => json_encode($data, \JSON_THROW_ON_ERROR));
        $container = new Container();
        $container->set('serializer', $serializer);
        $controller->setContainer($container);

        return $controller;
    }

    private function createBus(): MessageBusInterface
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }

    public function testImportUrlStartsTheChainWithTheFirstBannerType(): void
    {
        [$user, $account, $profile] = self::createOwner();

        $response = $this->createController()->apiGameProfilePullsImportUrl($user, $account, $profile, new ImportConveneUrlRequest('  '.self::url()."\n"), $this->tracker, $this->createBus());

        $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode());
        $this->assertStringNotContainsString(self::RECORD_ID, (string) $response->getContent(), 'The record id is never returned');
        $operation = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['operation'];
        $this->assertSame(['powershell_import', 'queued', 5, 1], [$operation['kind'], $operation['status'], $operation['profile_id'], $operation['user_id']]);
        $this->assertCount(13, $operation['banners']);
        $this->assertSame(['gacha_type' => '1', 'name' => 'Featured Resonator Convene', 'status' => 'queued'], array_intersect_key($operation['banners']['1'], ['gacha_type' => 1, 'name' => 1, 'status' => 1]));
        $this->assertSame('Memory Journey Weapon Convene', $operation['banners']['13']['name']);

        $this->assertCount(1, $this->dispatched);
        $message = $this->dispatched[0];
        $this->assertInstanceOf(ImportConveneRecordsMessage::class, $message);
        $this->assertSame([$operation['id'], 5, 1, 0], [$message->getOperationId(), $message->getGameProfileId(), $message->getCardPoolType(), $message->getLockAttempt()]);
        // The URL waits next to the operation: the queued message, which may be parked on failure, has none
        $this->assertStringNotContainsString(self::RECORD_ID, serialize($message));
        $this->assertSame(self::url(), $this->tracker->getConveneUrl($operation['id']));
        $this->assertStringNotContainsString(self::RECORD_ID, json_encode($this->tracker->getOperation($operation['id']), \JSON_THROW_ON_ERROR));
        $this->assertNotNull($this->tracker->getActiveOperationForProfile(5));
    }

    public function testImportUrlRefusesInvalidAndForeignLinks(): void
    {
        [$user, $account, $profile] = self::createOwner();
        $controller = $this->createController();
        $bus = $this->createBus();

        $cases = [
            'https://example.com/aki/gacha/index.html#/record?player_id=1' => 'This is not a convene history URL: unexpected host.',
            'not a link' => 'This is not a convene history URL',
            self::url().str_repeat('a', 2048) => 'This is not a convene history URL.',
            self::url('600000002') => 'This link belongs to another player (UID 600000002): open the Convene History in game with the account of this profile.',
            self::url(self::UID, '591d6af3a3090d8ea00d8f86cf6d7501') => 'This link belongs to another server than the one of this profile.',
        ];
        foreach ($cases as $url => $expected) {
            try {
                $controller->apiGameProfilePullsImportUrl($user, $account, $profile, new ImportConveneUrlRequest($url), $this->tracker, $bus);
                $this->fail('Refusal expected for: '.$expected);
            } catch (UnprocessableEntityHttpException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
                $this->assertStringNotContainsString(self::RECORD_ID, $e->getMessage());
            }
        }

        $this->assertSame([], $this->dispatched);
        $this->assertNull($this->tracker->getActiveOperationForProfile(5));
    }

    public function testImportUrlRefusesAForeignProfileAndASecondImport(): void
    {
        [$user, $account, $profile] = self::createOwner();
        [, , $foreignProfile] = self::createOwner();
        $controller = $this->createController();
        $bus = $this->createBus();

        try {
            $controller->apiGameProfilePullsImportUrl($user, $account, $foreignProfile, new ImportConveneUrlRequest(self::url()), $this->tracker, $bus);
            $this->fail('A profile of another account must be refused.');
        } catch (BadRequestHttpException $e) {
            $this->assertSame('Game profile does not belong to this account.', $e->getMessage());
        }

        $controller->apiGameProfilePullsImportUrl($user, $account, $profile, new ImportConveneUrlRequest(self::url()), $this->tracker, $bus);

        $this->expectException(ConflictHttpException::class);
        $controller->apiGameProfilePullsImportUrl($user, $account, $profile, new ImportConveneUrlRequest(self::url()), $this->tracker, $bus);
    }

    /**
     * A failed dispatch is a 503 the frontend can show, not a 500: the operation is closed and its URL dropped.
     */
    public function testAFailedDispatchClosesTheOperationWithAUserFacingError(): void
    {
        [$user, $account, $profile] = self::createOwner();
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('transport down '.self::url()));

        try {
            $this->createController()->apiGameProfilePullsImportUrl($user, $account, $profile, new ImportConveneUrlRequest(self::url()), $this->tracker, $bus);
            $this->fail('The failure must be reported.');
        } catch (KurogamesException $e) {
            $this->assertInstanceOf(UserFacingHttpExceptionInterface::class, $e);
            $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $e->getStatusCode());
            $this->assertSame('The import could not be queued. Please try again in a moment.', $e->getMessage());
            $this->assertNull($e->getPrevious(), 'The transport error may quote the message: it is not chained');
        }

        $this->assertNull($this->tracker->getActiveOperationForProfile(5));
        $pointer = (new \ReflectionProperty(PullOperationTracker::class, 'cachePool'))->getValue($this->tracker);
        $this->assertStringNotContainsString(self::RECORD_ID, serialize($pointer->getValues()), 'The URL of a closed operation is dropped');
    }

    public function testAFailedBackupDispatchIsAUserFacingErrorAndLeavesNoFile(): void
    {
        [$user, $account, $profile] = self::createOwner();
        [$manager] = $this->createImportServices();
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willThrowException(new \RuntimeException('transport down'));
        $request = new Request(request: ['importer' => 'wuwatracker'], files: ['file' => $this->upload()]);

        try {
            $this->createController()->apiGameProfilePullsImportBackup($request, $user, $account, $profile, $manager, $this->tracker, $bus);
            $this->fail('The failure must be reported.');
        } catch (KurogamesException $e) {
            $this->assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $e->getStatusCode());
            $this->assertNull($e->getPrevious());
        }

        $this->assertSame([], $this->tempFiles());
        $this->assertNull($this->tracker->getActiveOperationForProfile(5));
    }

    /**
     * An import whose chain broke stays "running" in the cache for an hour: after five minutes without an update
     * it is closed and a new import can start.
     */
    public function testAnImportThatStoppedRespondingDoesNotBlockANewOne(): void
    {
        [$user, $account, $profile] = self::createOwner();
        $controller = $this->createController();
        $bus = $this->createBus();

        $first = json_decode((string) $controller->apiGameProfilePullsImportUrl($user, $account, $profile, new ImportConveneUrlRequest(self::url()), $this->tracker, $bus)->getContent(), true, 512, \JSON_THROW_ON_ERROR)['operation'];

        // Still alive four minutes later
        $this->clock->modify('+4 minutes');
        try {
            $controller->apiGameProfilePullsImportUrl($user, $account, $profile, new ImportConveneUrlRequest(self::url()), $this->tracker, $bus);
            $this->fail('A live import blocks a second one.');
        } catch (ConflictHttpException) {
        }

        $this->clock->modify('+2 minutes');
        $second = json_decode((string) $controller->apiGameProfilePullsImportUrl($user, $account, $profile, new ImportConveneUrlRequest(self::url()), $this->tracker, $bus)->getContent(), true, 512, \JSON_THROW_ON_ERROR)['operation'];

        $this->assertNotSame($first['id'], $second['id']);
        $dead = $this->tracker->getOperation($first['id']);
        $this->assertSame(['failed', PullOperationTracker::STALE_MESSAGE], [$dead['status'], $dead['error']]);
        $this->assertSame('failed', $dead['banners']['13']['status']);
        $this->assertNull($this->tracker->getConveneUrl($first['id']), 'The URL of the dead import is dropped');
        $this->assertSame($second['id'], $this->tracker->getActiveOperationForProfile(5)['id']);
        $this->assertCount(2, $this->dispatched);
    }

    public function testADeadBackupImportDoesNotBlockANewOne(): void
    {
        [$user, $account, $profile] = self::createOwner();
        [$manager] = $this->createImportServices();
        $dead = $this->tracker->startBackupImport(5, 1, 'wuwatracker', 'wuwatracker.com', 1);
        $this->clock->modify('+301 seconds');

        $response = $this->createController()->apiGameProfilePullsImportBackup(new Request(request: ['importer' => 'wuwatracker'], files: ['file' => $this->upload()]), $user, $account, $profile, $manager, $this->tracker, $this->createBus());

        $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode());
        $this->assertSame('failed', $this->tracker->getOperation($dead['id'])['status']);
    }

    private function upload(string $playerId = self::UID, string $name = 'export.json'): UploadedFile
    {
        $source = $this->projectDir.'/src_'.bin2hex(random_bytes(4)).'_'.$name;
        file_put_contents($source, json_encode(['siteVersion' => 'v4.8.34', 'version' => '0.0.2', 'date' => '2026-11-28T18:05:53.522Z', 'playerId' => $playerId, 'pulls' => [
            ['cardPoolType' => 1, 'resourceId' => 1503, 'qualityLevel' => 5, 'name' => 'Verina', 'time' => '2026-07-12T21:46:44+00:00', 'isSorted' => true, 'group' => 1],
            ['cardPoolType' => 3, 'resourceId' => 21040023, 'qualityLevel' => 3, 'name' => 'Originite: Type IV', 'time' => '2026-07-12T21:40:00+00:00', 'isSorted' => true, 'group' => 1],
        ]], \JSON_THROW_ON_ERROR));

        return new UploadedFile($source, $name, 'application/json', null, true);
    }

    /**
     * @return array{PullBackupImporterManager, PullBackupImportService}
     */
    private function createImportServices(): array
    {
        $manager = new PullBackupImporterManager([new WuwatrackerExportImporter(new WutheringWavesService(new NullLogger()))]);
        $manualPullService = $this->createStub(ManualPullService::class);
        $manualPullService->method('realign')->willReturn(new FillerPlan());
        $merger = new ConveneRecordMerger($this->createStub(EntityManagerInterface::class), $this->createStub(KurogamesPullRepository::class), $manualPullService, new WwCatalog(new ArrayAdapter()));

        return [$manager, new PullBackupImportService($manager, $merger, new LockFactory(new InMemoryStore()))];
    }

    /**
     * @return list<string>
     */
    private function tempFiles(): array
    {
        return glob($this->projectDir.'/var/tmp/kurogames_pull_imports/*') ?: [];
    }

    public function testBackupImportQueuesTheValidatedFile(): void
    {
        [$user, $account, $profile] = self::createOwner();
        [$manager, $service] = $this->createImportServices();
        $request = new Request(request: ['importer' => 'wuwatracker'], files: ['file' => $this->upload()]);

        $response = $this->createController()->apiGameProfilePullsImportBackup($request, $user, $account, $profile, $manager, $this->tracker, $this->createBus());

        $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode());
        $operation = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['operation'];
        $this->assertSame(['backup_import', 'wuwatracker', 2], [$operation['kind'], $operation['importer_key'], $operation['total']]);
        $this->assertSame(['1', '3'], array_map(strval(...), array_keys($operation['banners'])));

        $this->assertCount(1, $this->dispatched);
        $message = $this->dispatched[0];
        $this->assertInstanceOf(ImportPullsBackupMessage::class, $message);
        $this->assertSame([$operation['id'], 5, 'wuwatracker', true], [$message->getOperationId(), $message->getGameProfileId(), $message->getImporterKey(), $message->shouldDeleteFileAfter()]);
        $this->assertSame($this->tempFiles(), [$message->getFilePath()]);
        $this->assertMatchesRegularExpression('#/[0-9a-f-]{36}\.json$#', $message->getFilePath(), 'Server-generated file name');
    }

    public function testBackupImportRefusesBadUploadsWithoutLeavingFiles(): void
    {
        [$user, $account, $profile] = self::createOwner();
        [$manager, $service] = $this->createImportServices();
        $controller = $this->createController();
        $bus = $this->createBus();

        $cases = [
            'Importer "paimon" is not supported for Wuthering Waves.' => new Request(request: ['importer' => 'paimon'], files: ['file' => $this->upload()]),
            'Please upload a valid backup file.' => new Request(request: ['importer' => 'wuwatracker']),
            'Unsupported file extension ".csv". Expected: .json.' => new Request(request: ['importer' => 'wuwatracker'], files: ['file' => $this->upload(self::UID, 'export.csv')]),
            'This export belongs to another player (UID 600000002).' => new Request(request: ['importer' => 'wuwatracker'], files: ['file' => $this->upload('600000002')]),
        ];
        foreach ($cases as $expected => $request) {
            try {
                $controller->apiGameProfilePullsImportBackup($request, $user, $account, $profile, $manager, $this->tracker, $bus);
                $this->fail('Refusal expected: '.$expected);
            } catch (BadRequestHttpException $e) {
                $this->assertSame($expected, $e->getMessage());
            }
        }

        $this->assertSame([], $this->dispatched);
        $this->assertSame([], $this->tempFiles());
        $this->assertNull($this->tracker->getActiveOperationForProfile(5));

        // An import already running: nothing else starts
        $this->tracker->startBackupImport(5, 1, 'wuwatracker', 'wuwatracker.com', 1);
        $this->expectException(ConflictHttpException::class);
        $controller->apiGameProfilePullsImportBackup(new Request(request: ['importer' => 'wuwatracker'], files: ['file' => $this->upload()]), $user, $account, $profile, $manager, $this->tracker, $bus);
    }

    public function testOperationStatusIsBoundToTheProfile(): void
    {
        [, $account, $profile] = self::createOwner();
        $controller = $this->createController();
        $own = $this->tracker->startBackupImport(5, 1, 'wuwatracker', 'wuwatracker.com', 1);
        $other = $this->tracker->startBackupImport(6, 1, 'wuwatracker', 'wuwatracker.com', 1);

        $response = $controller->apiGameProfilePullsOperationStatus($account, $profile, $own['id'], $this->tracker);
        $this->assertSame($own['id'], json_decode((string) $response->getContent(), true)['operation']['id']);

        foreach ([$other['id'], 'unknown'] as $operationId) {
            try {
                $controller->apiGameProfilePullsOperationStatus($account, $profile, $operationId, $this->tracker);
                $this->fail('An operation of another profile must not be found.');
            } catch (NotFoundHttpException $e) {
                $this->assertSame('Pull operation not found.', $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(int $id, string $pulledAt, int $rarity, int $resourceId, string $name): array
    {
        return [
            'id' => $id, 'cardPoolType' => 1, 'pulledAt' => $pulledAt, 'groupPosition' => 0, 'resourceId' => $resourceId,
            'resourceType' => $resourceId < 10000 ? 'resonator' : 'weapon', 'name' => $name, 'rarity' => $rarity, 'origin' => PullOrigin::Recorded, 'declaredPity' => null, 'isUp' => null,
        ];
    }

    /**
     * @return array{KurogamesPullRepository, KurogamesPullStatsCalculator, PullItemIconUrlBuilder}
     */
    private function createReadServices(): array
    {
        $repository = $this->createStub(KurogamesPullRepository::class);
        $repository->method('findUsedCardPoolTypes')->willReturn([1, 8]);
        $repository->method('findBannerRows')->willReturnCallback(static fn (KurogamesGameProfile $profile, int $type): array => match ($type) {
            1 => [
                self::row(1, '2026-07-20 10:00:00', 3, 21040023, 'Originite: Type IV'),
                self::row(2, '2026-07-20 10:01:00', 4, 21020044, 'Variation'),
                self::row(3, '2026-07-20 10:02:00', 5, 1304, 'Jinhsi'),
            ],
            8 => [self::row(4, '2026-08-01 10:00:00', 3, 21040023, 'Originite: Type IV')],
            default => [],
        });

        // The icon pipeline looks the item up by its id
        $iconUrlBuilder = $this->createStub(PullItemIconUrlBuilder::class);
        $iconUrlBuilder->method('enrichPullRows')->willReturnCallback(static fn (string|object $gameService, array $rows): array => array_map(
            static fn (array $row): array => $row + ['icon_url' => null !== $row['item_id'] ? '/icons/'.$row['item_id'].'.webp' : null],
            $rows,
        ));

        return [$repository, new KurogamesPullStatsCalculator(new PullGapPlanner(), WwCatalogFixture::builtCatalog(new ArrayAdapter())), $iconUrlBuilder];
    }

    public function testOverviewGivesNoTopicWhenTheCookieLacksIt(): void
    {
        [, $account, $profile] = self::createOwner();
        [$repository, $calculator, $iconUrlBuilder] = $this->createReadServices();
        [$manager] = $this->createImportServices();

        // The cookie could not carry the topic (no cookie at all, or another bundle's topics only): the page polls
        foreach ([$this->mercureCookie(), $this->mercureCookie('https://books.valdi.ovh/libraries/{library}/{list}')] as $cookie) {
            $response = $this->createController()->apiGameProfilePullsOverview(Request::create('https://games.test/api/kurogames/accounts/1/gameProfiles/5/pulls/overview'), $account, $profile, $repository, $calculator, $iconUrlBuilder, $manager, $this->tracker, $cookie);

            $this->assertNull(json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['mercure_topic']);
        }
    }

    public function testOverviewListsTheMainBannersAndTheOnesWithPulls(): void
    {
        [, $account, $profile] = self::createOwner();
        [$repository, $calculator, $iconUrlBuilder] = $this->createReadServices();
        [$manager] = $this->createImportServices();

        $cookie = $this->mercureCookie('https://games.test/kurogames/users/1/pulls/progress');
        $request = Request::create('https://games.test/api/kurogames/accounts/1/gameProfiles/5/pulls/overview');

        $response = $this->createController()->apiGameProfilePullsOverview($request, $account, $profile, $repository, $calculator, $iconUrlBuilder, $manager, $this->tracker, $cookie);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame(['1', '2', '3', '4', '8'], array_column($data['banners'], 'key'));
        $this->assertSame(4, $data['total_pulls']);
        $this->assertArrayHasKey('rarity_config', $data);
        $this->assertSame([['month' => '2026-07', 'total' => 3, 's_count' => 1, 'a_count' => 1], ['month' => '2026-08', 'total' => 1, 's_count' => 0, 'a_count' => 0]], $data['monthly_timeline']);
        $this->assertTrue($request->attributes->get(self::MERCURE_COOKIE_SET), 'the overview sets the site Mercure cookie');
        $this->assertSame('https://games.test/kurogames/users/1/pulls/progress', $data['mercure_topic'], 'the topic of the owner of the profile');
        $this->assertNull($data['active_operation']);

        // A live import is reported, one that stopped responding is closed instead of locking the page
        $operation = $this->tracker->startBackupImport(5, 1, 'wuwatracker', 'wuwatracker.com', 1);
        $overview = fn (): array => json_decode((string) $this->createController()->apiGameProfilePullsOverview(Request::create($request->getUri()), $account, $profile, $repository, $calculator, $iconUrlBuilder, $manager, $this->tracker, $cookie)->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame($operation['id'], $overview()['active_operation']['id']);
        $this->clock->modify('+6 minutes');
        $this->assertNull($overview()['active_operation']);
        $this->assertSame('failed', $this->tracker->getOperation($operation['id'])['status']);
        $this->assertSame([['key' => 'wuwatracker', 'label' => 'wuwatracker.com', 'accepted_extensions' => ['.json'], 'accept' => '.json']], array_map(
            static fn (array $importer): array => array_intersect_key($importer, ['key' => 1, 'label' => 1, 'accepted_extensions' => 1, 'accept' => 1]),
            $data['available_backup_importers'],
        ));

        $featured = $data['banners'][0];
        $this->assertSame(['Featured Resonator Convene', 3, 1, 1, 1, 80, 10], [$featured['name'], $featured['total_pulls'], $featured['s_count'], $featured['a_count'], $featured['b_count'], $featured['s_max_pity'], $featured['a_max_pity']]);
        $s = $featured['recent_s_pulls'][0];
        $this->assertSame(['Jinhsi', '1304', true, 3, '/icons/1304.webp'], [$s['name'], $s['item_id'], $s['is_up'], $s['pity'], $s['icon_url']]);
        $this->assertSame('/icons/1304.webp', $featured['oldest_s']['icon_url']);
        $this->assertSame('/icons/1610.webp', $featured['pools'][0]['featured'][0]['icon_url'], 'Featured items of the phase get their icon');
        $this->assertSame(0, $data['banners'][1]['total_pulls']);
    }

    public function testListFiltersAndPaginatesABanner(): void
    {
        [, $account, $profile] = self::createOwner();
        [$repository, $calculator, $iconUrlBuilder] = $this->createReadServices();
        $controller = $this->createController();

        $response = $controller->apiGameProfilePullsList(new Request(['banner' => '1', 'rarities' => '4,5,x', 'limit' => '5']), $account, $profile, $repository, $calculator, $iconUrlBuilder);
        $data = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame([2, 1, 5], [$data['total'], $data['page'], $data['limit']]);
        $this->assertSame(['Jinhsi', 'Variation'], array_column($data['items'], 'name'));
        $this->assertSame([true, false], array_column($data['items'], 'is_up'));
        $this->assertSame(['/icons/1304.webp', '/icons/21020044.webp'], array_column($data['items'], 'icon_url'));
        $this->assertSame('1', $data['banner']['key']);

        // One phase: the list is filtered, the summary stays the one of the whole banner
        foreach ([$data['banner']['pools'][0]['key'] => 3, 'phase:99' => 0] as $pool => $total) {
            $filtered = json_decode((string) $controller->apiGameProfilePullsList(new Request(['banner' => '1', 'pool' => $pool]), $account, $profile, $repository, $calculator, $iconUrlBuilder)->getContent(), true);
            $this->assertSame([$total, $data['banner']], [$filtered['total'], $filtered['banner']]);
        }

        // The first banner without a key
        $data = json_decode((string) $controller->apiGameProfilePullsList(new Request(), $account, $profile, $repository, $calculator, $iconUrlBuilder)->getContent(), true);
        $this->assertSame(['1', 3], [$data['banner']['key'], $data['total']]);

        $data = json_decode((string) $controller->apiGameProfilePullsList(new Request(['category' => '8']), $account, $profile, $repository, $calculator, $iconUrlBuilder)->getContent(), true);
        $this->assertSame(['8', 'New Journey Resonator Convene', 1], [$data['banner']['key'], $data['banner']['name'], $data['total']]);

        $this->expectExceptionObject(new BadRequestHttpException('Unknown banner "nope".'));
        $controller->apiGameProfilePullsList(new Request(['banner' => 'nope']), $account, $profile, $repository, $calculator, $iconUrlBuilder);
    }

    public function testManualPullActionsDelegateToTheService(): void
    {
        [, $account, $profile] = self::createOwner();
        [, , $foreignProfile] = self::createOwner();
        $controller = $this->createController();
        $pull = (new KurogamesPull())->setGameProfile($profile)->setCardPoolType(1);
        (new \ReflectionProperty(KurogamesPull::class, 'id'))->setValue($pull, 9);
        $foreignPull = (new KurogamesPull())->setGameProfile($foreignProfile);
        $request = new CreateManualPullRequest('1', 'Jinhsi', '2026-06-01 09:00:00', 70, null, '1304');

        $service = $this->createMock(ManualPullService::class);
        $service->expects($this->once())->method('getSuggestions')->with('2')->willReturn([['item_id' => '21050116', 'name' => 'Blooming Jadehaven', 'item_type' => 'weapon', 'item_type_label' => 'Weapon', 'rarity' => 5]]);
        $service->expects($this->once())->method('createManualS')->with($profile, $request)->willReturn($pull);
        $service->expects($this->once())->method('declarePity')->with($profile, $pull, 42);
        $service->expects($this->once())->method('deleteManual')->with($profile, $pull);
        [, , $iconUrlBuilder] = $this->createReadServices();

        $suggestions = json_decode((string) $controller->apiGameProfilePullsManualSuggestions($account, $profile, $service, $iconUrlBuilder, '2')->getContent(), true);
        $this->assertSame([true, []], [$suggestions['allow_free_text'], $suggestions['item_types']]);
        $this->assertSame('/icons/21050116.webp', $suggestions['items'][0]['icon_url']);

        $created = $controller->apiGameProfilePullsManualCreate($account, $profile, $request, $service);
        $this->assertSame(Response::HTTP_CREATED, $created->getStatusCode());
        $this->assertSame(['success' => true, 'pull_id' => 9], json_decode((string) $created->getContent(), true));

        $this->assertSame(['success' => true], json_decode((string) $controller->apiGameProfilePullsDeclaredPity($account, $profile, $pull, new DeclarePityRequest(42), $service)->getContent(), true));
        $this->assertSame(['success' => true], json_decode((string) $controller->apiGameProfilePullsManualDelete($account, $profile, $pull, $service)->getContent(), true));

        // A pull of another profile is not found, whatever the action
        foreach ([
            fn () => $controller->apiGameProfilePullsDeclaredPity($account, $profile, $foreignPull, new DeclarePityRequest(42), $service),
            fn () => $controller->apiGameProfilePullsManualDelete($account, $profile, $foreignPull, $service),
        ] as $call) {
            try {
                $call();
                $this->fail('A pull of another profile must not be found.');
            } catch (NotFoundHttpException $e) {
                $this->assertSame('Pull not found.', $e->getMessage());
            }
        }
    }
}
