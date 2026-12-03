<?php

namespace App\Tests\HoyoverseBundle\Command;

use App\GamesBundle\Model\Pull\PullImportSummary;
use App\GamesBundle\Service\Pull\LzStringDecoder;
use App\HoyoverseBundle\Command\HoyoverseImportPullsCommand;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Message\Profile\ImportPullsBackupMessage;
use App\HoyoverseBundle\Repository\HoyoverseGameProfileRepository;
use App\HoyoverseBundle\Service\HonkaiStarRailService;
use App\HoyoverseBundle\Service\Pull\HoyoverseServerTimezoneResolver;
use App\HoyoverseBundle\Service\Pull\Importer\StarRailStationBackupPullImporter;
use App\HoyoverseBundle\Service\Pull\Importer\StarRailStationPullRecordFactory;
use App\HoyoverseBundle\Service\Pull\NanokaCatalogService;
use App\HoyoverseBundle\Service\Pull\PullBackupImporterManager;
use App\HoyoverseBundle\Service\Pull\PullBackupImportService;
use App\HoyoverseBundle\Service\Pull\PullOperationTracker;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * hoyoverse:import-pulls with the Star Rail Station backup importer (sources to choose) and a stubbed import service.
 */
class HoyoverseImportPullsCommandTest extends TestCase
{
    private const string BACKUP = __DIR__ . '/../Fixtures/StarRailStation/backup-two-profiles.dat';

    /** @var list<list<string>|null> */
    private array $importedSources = [];

    /** @var list<object> */
    private array $dispatched = [];

    private function createTester(): CommandTester
    {
        $profile = (new HoyoverseGameProfile())->setGameId(HonkaiStarRailService::GAME_ID)->setNickname('Trailblazer');
        (new \ReflectionProperty(HoyoverseGameProfile::class, 'id'))->setValue($profile, 10);
        $repository = $this->createStub(HoyoverseGameProfileRepository::class);
        $repository->method('find')->willReturn($profile);

        $catalog = new NanokaCatalogService(new MockHttpClient(static fn (): MockResponse => new MockResponse('{}', ['http_code' => 404])), new ArrayAdapter());
        $importer = new StarRailStationBackupPullImporter(
            new LzStringDecoder(),
            new StarRailStationPullRecordFactory($catalog, new HoyoverseServerTimezoneResolver()),
        );

        $importService = $this->createStub(PullBackupImportService::class);
        $importService->method('import')->willReturnCallback(function (...$args): PullImportSummary {
            $this->importedSources[] = $args[6] ?? null;

            return new PullImportSummary('star_rail_station_backup', 'Star Rail Station (Backup)', 6, 6, 0, [], true);
        });

        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            $this->dispatched[] = $message;

            return new Envelope($message);
        });

        $hsrService = new HonkaiStarRailService(new NullLogger());

        return new CommandTester(new HoyoverseImportPullsCommand(
            $repository,
            new PullBackupImporterManager([$importer]),
            $importService,
            new PullOperationTracker(new ArrayAdapter(), $this->createStub(HubInterface::class), 'games.test'),
            $bus,
            new ServiceLocator([HonkaiStarRailService::GAME_ID => static fn () => $hsrService]),
        ));
    }

    public function testBackupWithSeveralProfilesNeedsSourcesAndListsThem(): void
    {
        $tester = $this->createTester();

        $this->assertSame(Command::FAILURE, $tester->execute(['profileId' => '10', 'importer' => 'star_rail_station_backup', 'file' => self::BACKUP, '--dry-run' => true]));
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Main ✨🐱', $display);
        $this->assertStringContainsString('choose them with --source=KEY', $display);
        $this->assertSame([], $this->importedSources);

        $this->assertSame(Command::FAILURE, $tester->execute(['profileId' => '10', 'importer' => 'star_rail_station_backup', 'file' => self::BACKUP, '--source' => ['9'], '--dry-run' => true]));
        $this->assertStringContainsString('Unknown source(s): 9.', $tester->getDisplay());
        $this->assertSame([], $this->importedSources);
    }

    public function testChosenSourcesReachTheImportInBothModes(): void
    {
        $tester = $this->createTester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['profileId' => '10', 'importer' => 'star_rail_station_backup', 'file' => self::BACKUP, '--source' => ['2', '1', '2'], '--dry-run' => true]));
        $this->assertSame([['2', '1']], $this->importedSources);

        $this->assertSame(Command::SUCCESS, $tester->execute(['profileId' => '10', 'importer' => 'star_rail_station_backup', 'file' => self::BACKUP, '--source' => ['1'], '--async' => true]));
        $this->assertCount(1, $this->dispatched);
        $this->assertInstanceOf(ImportPullsBackupMessage::class, $this->dispatched[0]);
        $this->assertSame(['1'], $this->dispatched[0]->getSourceKeys());
        $this->assertFalse($this->dispatched[0]->shouldDeleteFileAfter());
    }
}
