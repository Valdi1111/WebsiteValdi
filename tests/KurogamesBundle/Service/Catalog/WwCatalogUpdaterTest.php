<?php

namespace App\Tests\KurogamesBundle\Service\Catalog;

use App\KurogamesBundle\Command\WwCatalogUpdateCommand;
use App\KurogamesBundle\Message\Batch\WwCatalogUpdateMessage;
use App\KurogamesBundle\MessageHandler\Batch\WwCatalogUpdateHandler;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\Catalog\WwCatalogUpdater;
use App\Tests\GamesBundle\Fixtures\RecordingPullImageWarmup;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class WwCatalogUpdaterTest extends TestCase
{
    public function testUpdateSavesTheCatalogAndCountsIt(): void
    {
        $pool = new ArrayAdapter();
        $catalog = new WwCatalog($pool);

        $images = new RecordingPullImageWarmup();
        $result = new WwCatalogFixture()->updater($catalog, $images)->update();

        $this->assertSame(['wuwa'], $images->started, 'The images of the new items');
        $this->assertSame($catalog->getBuiltAt(), $result['built_at']);
        $this->assertSame(
            ['live' => '3.8', 'latest' => '4.0.0', 'items' => 12, 'new_items' => 12, 'resonators' => 7, 'weapons' => 5, 'resonator_phases' => 3, 'weapon_phases' => 2, 'missing_previews' => 0, 'unresolved_names' => 0],
            array_diff_key($result, ['built_at' => true]),
        );
        // Saved in the pool: a fresh reader sees it, without the build counters
        $stored = new WwCatalog($pool)->all();
        $this->assertSame(['built_at', 'versions', 'items', 'phases'], array_keys($stored));
        $this->assertSame('Yangyang: Xuanling', $stored['items'][1610]['name']);
    }

    public function testSecondUpdateCountsOnlyTheNewItems(): void
    {
        $catalog = new WwCatalog(new ArrayAdapter());
        new WwCatalogFixture([WwCatalogFixture::NANOKA.'manifest.json' => ['ww' => ['live' => '3.8', 'latest' => '3.8']]])->updater($catalog)->update();

        $result = new WwCatalogFixture()->updater($catalog)->update();

        $this->assertSame(12, $result['items']);
        // Anna and Old Fang, only in the latest version
        $this->assertSame(2, $result['new_items']);
    }

    public function testFailedRebuildKeepsThePreviousCatalog(): void
    {
        $catalog = WwCatalogFixture::builtCatalog(new ArrayAdapter());
        $previous = $catalog->all();

        try {
            new WwCatalogFixture([WwCatalogFixture::NANOKA.'ww/3.8/character.json' => null])->updater($catalog)->update();
            $this->fail('The update should have been aborted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('previous catalog kept', $e->getMessage());
            $this->assertStringContainsString('ww/3.8/character.json', $e->getMessage());
        }

        $this->assertSame($previous, $catalog->all());
        $catalog->reset();
        $this->assertSame($previous, $catalog->all());
    }

    /**
     * Resonator banner file with the given number of phases, oldest first.
     *
     * @return array<string, mixed>
     */
    private static function resonatorPhases(int $count): array
    {
        $banners = [];
        for ($i = 0; $i < $count; ++$i) {
            $start = new \DateTimeImmutable('2026-01-01 10:00:00')->modify(sprintf('+%d days', 21 * $i));
            $banners[] = WwCatalogFixture::banner(10001 + $i, sprintf('1.%d.1', $i), $start->format('Y-m-d H:i:s'), $start->modify('+21 days -1 second')->format('Y-m-d H:i:s'), ['Lynae']);
        }

        return [WwCatalogFixture::IRMINSUL.'v2/wuwa/banner-characters.json' => $banners];
    }

    private function catalogWithSixPhases(): WwCatalog
    {
        $catalog = new WwCatalog(new ArrayAdapter());
        new WwCatalogFixture(self::resonatorPhases(6))->updater($catalog)->update();
        $this->assertCount(6, $catalog->getPhases(WwCatalog::POOL_FEATURED_RESONATOR));

        return $catalog;
    }

    private static function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: string, message: string}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };
    }

    public function testTruncatedBannerFileKeepsThePreviousCatalog(): void
    {
        $catalog = $this->catalogWithSixPhases();

        try {
            new WwCatalogFixture(self::resonatorPhases(3))->updater($catalog)->update();
            $this->fail('The update should have been aborted.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('3 resonator phases, 3 fewer than the 6 of the stored catalog', $e->getMessage());
            $this->assertStringContainsString('--force', $e->getMessage());
        }

        $this->assertCount(6, $catalog->getPhases(WwCatalog::POOL_FEATURED_RESONATOR));
    }

    /**
     * The source sometimes merges or removes a phase: refusing every smaller list would freeze the catalog for
     * good. A small decrease is accepted with a warning.
     */
    public function testAFewPhasesFewerAreAcceptedWithAWarning(): void
    {
        $catalog = $this->catalogWithSixPhases();
        $logger = self::recordingLogger();

        $result = new WwCatalogUpdater(new WwCatalogFixture(self::resonatorPhases(4))->builder(), $catalog, $logger, new RecordingPullImageWarmup())->update();

        $this->assertSame(4, $result['resonator_phases']);
        $this->assertCount(4, $catalog->getPhases(WwCatalog::POOL_FEATURED_RESONATOR));
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => LogLevel::WARNING === $record['level']));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('4 resonator phases, 2 fewer than the 6 of the stored catalog', $warnings[0]['message']);
    }

    public function testForcedUpdateAcceptsAnyDecrease(): void
    {
        $catalog = $this->catalogWithSixPhases();
        $logger = self::recordingLogger();

        $result = new WwCatalogUpdater(new WwCatalogFixture(self::resonatorPhases(1))->builder(), $catalog, $logger, new RecordingPullImageWarmup())->update(true);

        $this->assertSame(1, $result['resonator_phases']);
        $this->assertCount(1, $catalog->getPhases(WwCatalog::POOL_FEATURED_RESONATOR));
        $this->assertContains(LogLevel::WARNING, array_column($logger->records, 'level'));
    }

    public function testCommandForceOptionRebuildsASmallerCatalog(): void
    {
        $catalog = $this->catalogWithSixPhases();
        $tester = new CommandTester(new WwCatalogUpdateCommand(new WwCatalogFixture(self::resonatorPhases(1))->updater($catalog)));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('--force', $tester->getDisplay());
        $this->assertCount(6, $catalog->getPhases(WwCatalog::POOL_FEATURED_RESONATOR));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--force' => true]), $tester->getDisplay());
        $this->assertCount(1, $catalog->getPhases(WwCatalog::POOL_FEATURED_RESONATOR));
    }

    /**
     * The scheduled update never forces.
     */
    public function testScheduledUpdateKeepsTheCatalogOnALargeDecrease(): void
    {
        $catalog = $this->catalogWithSixPhases();

        try {
            new WwCatalogUpdateHandler(new WwCatalogFixture(self::resonatorPhases(1))->updater($catalog))(new WwCatalogUpdateMessage());
            $this->fail('The update should have been aborted.');
        } catch (\RuntimeException) {
        }

        $this->assertCount(6, $catalog->getPhases(WwCatalog::POOL_FEATURED_RESONATOR));
    }

    public function testUnreadableSplashArtKeepsTheStoredOne(): void
    {
        $catalog = WwCatalogFixture::builtCatalog(new ArrayAdapter());

        $result = new WwCatalogFixture([WwCatalogFixture::NANOKA.'ww/3.8/en/character/1403.json' => null])->updater($catalog)->update();

        $this->assertSame(1, $result['missing_previews']);
        $this->assertSame('UIResources/Common/Image/PixActivity/T_ActivityRoleQiushui', $catalog->getItem(1403)->previewPath);
    }

    public function testCommandBuildsAndSavesTheCatalog(): void
    {
        $catalog = new WwCatalog(new ArrayAdapter());
        $command = new WwCatalogUpdateCommand(new WwCatalogFixture(WwCatalogFixture::filesWithAnUnresolvedRateUp())->updater($catalog));
        $this->assertSame('kurogames:ww-catalog:update', $command->getName());

        $tester = new CommandTester($command);
        $exitCode = $tester->execute([]);

        $display = $tester->getDisplay();
        $this->assertSame(Command::SUCCESS, $exitCode, $display);
        $this->assertStringContainsString('Wuthering Waves catalog updated', $display);
        $this->assertStringContainsString('3.8 (live), 4.0.0 (latest)', $display);
        $this->assertMatchesRegularExpression('/Items\s+12 \(12 new\)/', $display);
        $this->assertMatchesRegularExpression('/Resonators\s+7/', $display);
        $this->assertMatchesRegularExpression('/Weapons\s+5/', $display);
        $this->assertMatchesRegularExpression('/Resonator phases\s+3/', $display);
        $this->assertMatchesRegularExpression('/Weapon phases\s+2/', $display);
        $this->assertStringContainsString('1 rate-up names match no item', $display);
        $this->assertStringContainsString('Catalog saved.', $display);
        $this->assertTrue($catalog->isLoaded());
    }

    public function testCommandFailsWhenTheBuildIsAborted(): void
    {
        $catalog = new WwCatalog(new ArrayAdapter());
        $tester = new CommandTester(new WwCatalogUpdateCommand(new WwCatalogFixture([WwCatalogFixture::IRMINSUL.'v2/wuwa/weapons.json' => null])->updater($catalog)));

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertStringContainsString('previous catalog kept', $tester->getDisplay());
        $this->assertFalse($catalog->isLoaded());
    }

    public function testHandlerRebuildsTheCatalog(): void
    {
        $catalog = new WwCatalog(new ArrayAdapter());

        new WwCatalogUpdateHandler(new WwCatalogFixture()->updater($catalog))(new WwCatalogUpdateMessage());

        $this->assertSame('Aalto', $catalog->getItem(1403)?->name);
    }

    public function testAbortedScheduledUpdateThrowsForTheTransportRetry(): void
    {
        $updater = new WwCatalogFixture([WwCatalogFixture::NANOKA.'manifest.json' => null])->updater(new WwCatalog(new ArrayAdapter()));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('previous catalog kept');

        new WwCatalogUpdateHandler($updater)(new WwCatalogUpdateMessage());
    }
}
