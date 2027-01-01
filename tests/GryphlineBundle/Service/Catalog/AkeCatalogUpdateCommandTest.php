<?php

namespace App\Tests\GryphlineBundle\Service\Catalog;

use App\GryphlineBundle\Command\AkeCatalogUpdateCommand;
use App\GryphlineBundle\Service\Catalog\AkeCatalog;
use App\GryphlineBundle\Service\Catalog\AkeCatalogUpdater;
use App\Tests\GamesBundle\Fixtures\RecordingPullImageWarmup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class AkeCatalogUpdateCommandTest extends TestCase
{
    public function testBuildsSavesAndPrintsTheSummary(): void
    {
        $pool = new ArrayAdapter();
        $tester = new CommandTester($this->createCommand(new AkeDataFixture(), new AkeCatalog($pool)));

        $this->assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        $display = $tester->getDisplay();
        $this->assertStringContainsString(AkeDataFixture::LATEST, $display);
        $this->assertMatchesRegularExpression('/Items\s+6 \(6 new\)/', $display);
        $this->assertMatchesRegularExpression('/Operators\s+4/', $display);
        $this->assertMatchesRegularExpression('/Weapons\s+2/', $display);
        $this->assertMatchesRegularExpression('/6★\s+4 \(3 operators, 1 weapons\)/', $display);
        $this->assertMatchesRegularExpression('/Operator pools\s+6/', $display);
        $this->assertMatchesRegularExpression('/Weapon pools\s+3/', $display);
        $this->assertMatchesRegularExpression('/Banner runs\s+4/', $display);
        $this->assertStringNotContainsString('pool was stored', $display);
        $this->assertStringNotContainsString('No banner run', $display);

        $this->assertSame(AkeDataFixture::LATEST, new AkeCatalog($pool)->getVersion());
    }

    public function testManifestVersionOption(): void
    {
        $fixture = new AkeDataFixture();
        $catalog = new AkeCatalog(new ArrayAdapter());
        $tester = new CommandTester($this->createCommand($fixture, $catalog));

        $this->assertSame(Command::SUCCESS, $tester->execute(['--manifest-version' => AkeDataFixture::OLDER]), $tester->getDisplay());
        $this->assertContains(AkeDataFixture::OLDER_PATH . '/ItemTable.json', $fixture->requestedPaths);
        $this->assertSame(AkeDataFixture::OLDER, $catalog->getVersion());
        $this->assertMatchesRegularExpression('/Operators\s+1/', $tester->getDisplay());
    }

    public function testMissingPoolTableStillSavesTheCatalogAndWarns(): void
    {
        $catalog = new AkeCatalog(new ArrayAdapter());
        $fixture = new AkeDataFixture([AkeDataFixture::LATEST_PATH . '/' . AkeDataFixture::WEAPON_POOL_TABLE => null]);
        $tester = new CommandTester($this->createCommand($fixture, $catalog));

        $this->assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Items\s+6 \(6 new\)/', $display);
        $this->assertMatchesRegularExpression('/Operator pools\s+6/', $display);
        $this->assertMatchesRegularExpression('/Weapon pools\s+0/', $display);
        $this->assertMatchesRegularExpression('/Banner runs\s+2/', $display);
        $this->assertStringContainsString('No weapon pool was stored', $display);
        $this->assertStringNotContainsString('No operator pool was stored', $display);

        $this->assertSame(AkeDataFixture::LATEST, $catalog->getVersion());
        $this->assertNotNull($catalog->findPool('standard'));
        $this->assertNull($catalog->findPool('rerun_wpn_aglina'));
    }

    public function testAbortedBuildKeepsPreviousCatalogAndFails(): void
    {
        $catalog = new AkeCatalog(new ArrayAdapter());
        $catalog->save([
            'version' => AkeDataFixture::OLDER,
            'built_at' => '2026-11-16T06:00:00+01:00',
            'items' => ['chr_0005_chen' => ['id' => 'chr_0005_chen', 'name' => 'Chen Qianyu', 'rarity' => 5, 'type' => 'char']],
        ]);

        $tester = new CommandTester($this->createCommand(new AkeDataFixture(), $catalog));

        $this->assertSame(Command::FAILURE, $tester->execute(['--manifest-version' => '9.9.9@1-1']));
        $this->assertStringContainsString('previous catalog kept', $tester->getDisplay());
        $this->assertSame(AkeDataFixture::OLDER, $catalog->getVersion());
    }

    public function testIrminsulDownWithoutPreviousRunsWarns(): void
    {
        $catalog = new AkeCatalog(new ArrayAdapter());
        $tester = new CommandTester($this->createCommand(new AkeDataFixture(), $catalog, EndfieldIrminsulFixture::down()));

        $this->assertSame(Command::SUCCESS, $tester->execute([]), $tester->getDisplay());

        $display = $tester->getDisplay();
        $this->assertMatchesRegularExpression('/Banner runs\s+0/', $display);
        $this->assertStringContainsString('No banner run was stored', $display);
        $this->assertSame(AkeDataFixture::LATEST, $catalog->getVersion());
    }

    private function createCommand(AkeDataFixture $fixture, AkeCatalog $catalog, ?EndfieldIrminsulFixture $irminsul = null): AkeCatalogUpdateCommand
    {
        return new AkeCatalogUpdateCommand(new AkeCatalogUpdater(
            $fixture->builder(irminsul: $irminsul, previous: $catalog),
            $catalog,
            new NullLogger(),
            new RecordingPullImageWarmup(),
        ));
    }
}
