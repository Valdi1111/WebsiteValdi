<?php

namespace App\Tests\KurogamesBundle\Service\Catalog;

use App\KurogamesBundle\Service\Catalog\WwCatalogBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

class WwCatalogBuilderTest extends TestCase
{
    private const string IMAGES = 'UIResources/Common/Image/';

    public function testItemsComeFromTheLiveVersionThenFromTheLatestOne(): void
    {
        $fixture = new WwCatalogFixture();

        $catalog = $fixture->builder()->build();

        $this->assertSame(['live' => '3.8', 'latest' => '4.0.0'], $catalog['versions']);
        $this->assertSame([1213, 1304, 1403, 1503, 1509, 1601, 1610, 21010011, 21010114, 21020044, 21030045, 21050116], array_keys($catalog['items']));
        // The live entry wins over the latest one
        $this->assertSame('Aalto', $catalog['items'][1403]['name']);
        $this->assertSame(4, $catalog['items'][1403]['rarity']);
        // Only in the latest version
        $this->assertSame('Anna', $catalog['items'][1213]['name']);
        $this->assertSame('Old Fang', $catalog['items'][21010114]['name']);
        $this->assertSame('resonator', $catalog['items'][1610]['type']);
        $this->assertSame('weapon', $catalog['items'][21010011]['type']);
        $this->assertSame(1, $catalog['items'][21010011]['rarity']);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $catalog['built_at']));
    }

    public function testResonatorsGetTheRoundIconAndTheSplashArtOfTheirOriginalSkin(): void
    {
        $fixture = new WwCatalogFixture();

        $items = $fixture->builder()->build()['items'];

        $this->assertSame(self::IMAGES.'IconRoleHeadCircle256/T_IconRoleHeadCircle256_12_UI', $items[1403]['icon']);
        $this->assertSame(self::IMAGES.'PixActivity/T_ActivityRoleQiushui', $items[1403]['preview']);
        // Lowest sort index, not the first skin listed
        $this->assertSame(self::IMAGES.'PixActivity/T_ActivityRoleJinxi', $items[1304]['preview']);
        // The detail file is read from the version that lists the resonator
        $this->assertSame(self::IMAGES.'PixActivity/T_ActivityRoleAnna', $items[1213]['preview']);
        $this->assertContains(WwCatalogFixture::NANOKA.'ww/4.0.0/en/character/1213.json', $fixture->requestedUrls);
        $this->assertContains(WwCatalogFixture::NANOKA.'ww/3.8/en/character/1403.json', $fixture->requestedUrls);
        $this->assertNotContains(WwCatalogFixture::NANOKA.'ww/4.0.0/en/character/1403.json', $fixture->requestedUrls);
    }

    public function testWeaponsPreviewTheirIcon(): void
    {
        $items = new WwCatalogFixture()->builder()->build()['items'];

        $this->assertSame(self::IMAGES.'IconWeapon/T_IconWeapon21050116_UI', $items[21050116]['icon']);
        $this->assertSame($items[21050116]['icon'], $items[21050116]['preview']);
        // The path of the list is kept, whatever its file name
        $this->assertSame(self::IMAGES.'IconWeapon/T_IconWeapon_21030045_UI', $items[21030045]['icon']);
    }

    /**
     * @return iterable<string, array{mixed, ?string}>
     */
    public static function assetPathProvider(): iterable
    {
        yield 'object suffix' => ['/Game/Aki/UI/UIResources/Common/Image/IconWeapon/T_IconWeapon21010011_UI.T_IconWeapon21010011_UI', 'UIResources/Common/Image/IconWeapon/T_IconWeapon21010011_UI'];
        yield 'no suffix' => ['/Game/Aki/UI/UIResources/Common/Image/PixActivity/T_ActivityRoleQiushui', 'UIResources/Common/Image/PixActivity/T_ActivityRoleQiushui'];
        yield 'other root' => ['/Game/Other/T_Icon.T_Icon', null];
        yield 'path traversal' => ['/Game/Aki/UI/../../secret.T', null];
        yield 'empty' => ['/Game/Aki/UI/', null];
        yield 'not a string' => [null, null];
    }

    #[DataProvider('assetPathProvider')]
    public function testAssetPath(mixed $gamePath, ?string $expected): void
    {
        $this->assertSame($expected, WwCatalogBuilder::assetPath($gamePath));
    }

    public function testRateUpNamesAreResolvedWithTheIrminsulItems(): void
    {
        $logger = self::recordingLogger();

        $catalog = new WwCatalogFixture()->builder($logger)->build();

        $this->assertSame(
            [
                ['id' => 10039, 'version' => '3.5.0', 'title' => 'Starpath Reverbs', 'start' => ['at' => '2026-07-10 10:00:00', 'offset' => 8], 'end' => ['at' => '2026-08-19 11:59:59', 'offset' => null], 'up' => [1304], 'incomplete' => false],
                // "Yangyang Xuanling" is "Yangyang: Xuanling" on nanoka: mapped through the irminsul id
                ['id' => 10040, 'version' => '3.5.1', 'title' => null, 'start' => ['at' => '2026-07-10 10:00:00', 'offset' => 8], 'end' => ['at' => '2026-07-30 09:59:59', 'offset' => null], 'up' => [1610, 1403], 'incomplete' => false],
                ['id' => 10041, 'version' => '3.5.2', 'title' => null, 'start' => ['at' => '2026-07-30 10:00:00', 'offset' => null], 'end' => ['at' => '2026-08-19 11:59:59', 'offset' => null], 'up' => [1509, 1601], 'incomplete' => false],
            ],
            $catalog['phases']['resonator'],
        );
        $this->assertSame([[21050116, 21020044], [21020044]], array_column($catalog['phases']['weapon'], 'up'));
        $this->assertSame(0, $catalog['unresolved_names']);
        $this->assertSame([], array_filter($logger->records, static fn (array $record): bool => LogLevel::WARNING === $record['level']));
    }

    /**
     * A rate-up name that matches no item is left out of "up", and its phase is marked: the list is not the whole
     * list, so the catalog must not answer "not featured" from it.
     */
    public function testAPhaseWithAnUnresolvedRateUpNameIsMarkedIncomplete(): void
    {
        $logger = self::recordingLogger();

        $catalog = new WwCatalogFixture(WwCatalogFixture::filesWithAnUnresolvedRateUp())->builder($logger)->build();

        $this->assertSame([[1304], [1610, 1403], [1509, 1601]], array_column($catalog['phases']['resonator'], 'up'));
        $this->assertSame([false, false, true], array_column($catalog['phases']['resonator'], 'incomplete'));
        $this->assertSame([false, false], array_column($catalog['phases']['weapon'], 'incomplete'));
        $this->assertSame(1, $catalog['unresolved_names']);
        $warnings = array_values(array_filter($logger->records, static fn (array $record): bool => LogLevel::WARNING === $record['level']));
        $this->assertCount(1, $warnings);
        $this->assertSame('Nobody', $warnings[0]['context']['name']);
    }

    public function testPhaseTimesFollowTheWutheringRules(): void
    {
        $fixture = new WwCatalogFixture([
            WwCatalogFixture::IRMINSUL.'v2/wuwa/banner-characters.json' => [
                WwCatalogFixture::banner(10040, '3.5.1', '2026-07-10 10:00:00 UTC+8', '2026-07-30 11:59:59', ['Aalto']),
                WwCatalogFixture::banner(10041, '3.5.2', '2026-07-30 12:00:00', '2026-08-19 11:59:59', ['Taoqi']),
            ],
        ]);

        $phases = $fixture->builder()->build()['phases']['resonator'];

        $this->assertSame(['at' => '2026-07-30 09:59:59', 'offset' => null], $phases[0]['end']);
        $this->assertSame(['at' => '2026-07-30 10:00:00', 'offset' => null], $phases[1]['start']);
    }

    public function testUnreadableSplashArtKeepsThePreviousOneOrNone(): void
    {
        $logger = self::recordingLogger();
        $fixture = new WwCatalogFixture([
            WwCatalogFixture::NANOKA.'ww/3.8/en/character/1403.json' => null,
            WwCatalogFixture::NANOKA.'ww/3.8/en/character/1601.json' => null,
            // Readable, but without any portrait
            WwCatalogFixture::NANOKA.'ww/3.8/en/character/1503.json' => ['id' => 1503, 'skin' => []],
        ]);

        $catalog = $fixture->builder($logger)->build([1403 => ['preview' => 'UIResources/Common/Image/PixActivity/T_Previous']]);

        $this->assertSame('UIResources/Common/Image/PixActivity/T_Previous', $catalog['items'][1403]['preview']);
        $this->assertNull($catalog['items'][1601]['preview']);
        $this->assertNull($catalog['items'][1503]['preview']);
        $this->assertSame(self::IMAGES.'PixActivity/T_ActivityRoleXuanling', $catalog['items'][1610]['preview']);
        $this->assertSame(3, $catalog['missing_previews']);
        $this->assertCount(3, array_filter($logger->records, static fn (array $record): bool => str_contains($record['message'], 'splash art not found')));
    }

    public function testOneDataVersionIsReadOnce(): void
    {
        $fixture = new WwCatalogFixture([WwCatalogFixture::NANOKA.'manifest.json' => ['ww' => ['live' => '3.8', 'latest' => '3.8']]]);

        $catalog = $fixture->builder()->build();

        $this->assertArrayNotHasKey(1213, $catalog['items']);
        $this->assertCount(1, array_keys($fixture->requestedUrls, WwCatalogFixture::NANOKA.'ww/3.8/character.json', true));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function abortProvider(): iterable
    {
        yield 'no manifest' => [[WwCatalogFixture::NANOKA.'manifest.json' => null], 'manifest.json could not be read'];
        yield 'game missing from the manifest' => [[WwCatalogFixture::NANOKA.'manifest.json' => ['gi' => ['live' => '6.2']]], 'names no Wuthering Waves data version'];
        yield 'unsafe version' => [[WwCatalogFixture::NANOKA.'manifest.json' => ['ww' => ['live' => '../x']]], 'names no Wuthering Waves data version'];
        yield 'no live resonators' => [[WwCatalogFixture::NANOKA.'ww/3.8/character.json' => null], 'ww/3.8/character.json could not be read'];
        yield 'no latest weapons' => [[WwCatalogFixture::NANOKA.'ww/4.0.0/weapon.json' => null], 'ww/4.0.0/weapon.json could not be read'];
        yield 'invalid JSON' => [[WwCatalogFixture::NANOKA.'ww/3.8/weapon.json' => '<html>'], 'ww/3.8/weapon.json could not be read'];
        yield 'no usable item' => [[WwCatalogFixture::NANOKA.'ww/3.8/weapon.json' => ['1' => ['rank' => 5]]], 'ww/3.8/weapon.json has no usable item'];
        yield 'no irminsul items' => [[WwCatalogFixture::IRMINSUL.'v2/wuwa/characters.json' => null], '/v2/wuwa/characters.json'];
        yield 'no irminsul banners' => [[WwCatalogFixture::IRMINSUL.'v2/wuwa/banner-weapons.json' => null], '/v2/wuwa/banner-weapons.json'];
        yield 'no usable phase' => [[WwCatalogFixture::IRMINSUL.'v2/wuwa/banner-weapons.json' => [['id' => 1, 'version' => '1.0.1']]], 'banner-weapons.json has no usable phase'];
    }

    /**
     * @param array<string, mixed> $files
     */
    #[DataProvider('abortProvider')]
    public function testUnreadableSourceAbortsTheBuild(array $files, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        new WwCatalogFixture($files)->builder()->build();
    }

    private static function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };
    }
}
