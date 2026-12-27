<?php

namespace App\Tests\KurogamesBundle\Service\Pull;

use App\GamesBundle\Model\Pull\PullOrigin;
use App\GamesBundle\Service\Pull\Card\PullCardSectionFactory;
use App\GamesBundle\Service\Pull\PullGapPlanner;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Repository\KurogamesPullRepository;
use App\KurogamesBundle\Service\Pull\KurogamesPullCardBuilder;
use App\KurogamesBundle\Service\Pull\KurogamesPullStatsCalculator;
use App\KurogamesBundle\Service\WutheringWavesService;
use App\Tests\KurogamesBundle\Service\Catalog\WwCatalogFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;

/**
 * Shareable pulls card of a Wuthering Waves profile: one section per convene banner with pulls.
 */
class KurogamesPullCardBuilderTest extends TestCase
{
    private int $nextId = 1;

    private static function profile(string $gameBiz = WutheringWavesService::GAME_BIZ): KurogamesGameProfile
    {
        return (new KurogamesGameProfile())->setGameBiz($gameBiz)->setGameUid('600000001')->setRegion('Europe')->setNickname('Rover');
    }

    /**
     * @param array<int, list<array<string, mixed>>> $rowsByType
     */
    private function createBuilder(array $rowsByType): KurogamesPullCardBuilder
    {
        $repository = $this->createStub(KurogamesPullRepository::class);
        $repository->method('findBannerRows')->willReturnCallback(static fn (KurogamesGameProfile $profile, int $type): array => $rowsByType[$type] ?? []);

        $iconUrlBuilder = $this->createStub(PullItemIconUrlBuilder::class);
        $iconUrlBuilder->method('buildRowPath')->willReturnCallback(static fn (string|object $gameService, array $row): string => 'icons/'.$row['item_id'].'.webp');

        return new KurogamesPullCardBuilder(
            new WutheringWavesService(new NullLogger()),
            $repository,
            new KurogamesPullStatsCalculator(new PullGapPlanner(), WwCatalogFixture::builtCatalog(new ArrayAdapter())),
            new PullCardSectionFactory($iconUrlBuilder),
            new MockClock('2026-11-28 12:00:00 UTC'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $pulledAt, int $rarity, int $resourceId, string $name): array
    {
        return [
            'id' => $this->nextId++, 'cardPoolType' => 1, 'pulledAt' => $pulledAt, 'groupPosition' => 0, 'resourceId' => $resourceId,
            'resourceType' => $resourceId < 10000 ? 'resonator' : 'weapon', 'name' => $name, 'rarity' => $rarity, 'origin' => PullOrigin::Recorded, 'declaredPity' => null, 'isUp' => null,
        ];
    }

    public function testSupportsWutheringWavesProfilesAndListsTheThirteenBanners(): void
    {
        $builder = $this->createBuilder([]);

        $this->assertSame('kurogames', KurogamesPullCardBuilder::getProviderKey());
        $this->assertTrue($builder->supports(self::profile()));
        $this->assertFalse($builder->supports(self::profile('other')));
        $this->assertFalse($builder->supports(new GryphlineGameProfile()));

        $banners = $builder->getBanners(self::profile());
        $this->assertCount(13, $banners);
        $this->assertSame(['key' => '1', 'name' => 'Featured Resonator Convene'], $banners[0]);
        $this->assertSame([], $builder->getBanners(self::profile('other')));
    }

    public function testBuildsOneSectionPerBannerWithPulls(): void
    {
        $builder = $this->createBuilder([
            1 => [
                $this->row('2026-07-20 10:00:00', 3, 21040023, 'Originite: Type IV'),
                $this->row('2026-07-20 10:01:00', 5, 1304, 'Jinhsi'),
                $this->row('2026-07-20 10:02:00', 5, 1503, 'Verina'),
                $this->row('2026-07-20 10:03:00', 3, 21040023, 'Originite: Type IV'),
            ],
            5 => [$this->row('2026-07-01 10:00:00', 3, 21040023, 'Originite: Type IV')],
        ]);

        $card = $builder->buildCard(self::profile(), showPlayer: true);

        $this->assertSame(['Wuthering Waves', 'All banners', '5-Star', 'Convenes', 'Rover', '600000001'], [$card->gameName, $card->title, $card->sLabel, $card->pullLabel, $card->playerName, $card->playerUid]);
        $this->assertSame(['Featured Resonator Convene', 'Beginner Convene'], array_map(static fn ($section): string => $section->name, $card->sections));

        $featured = $card->sections[0];
        $this->assertSame([4, 2, 1, 80], [$featured->totalPulls, $featured->sCount, $featured->sPity, $featured->sMaxPity]);
        // Newest first; Verina lost the 50/50, Jinhsi is the rate-up of the running phase
        $this->assertSame([['Verina', 1, false, 'icons/1503.webp'], ['Jinhsi', 2, true, 'icons/1304.webp']], array_map(static fn ($item): array => [$item->name, $item->pity, $item->isUp, $item->iconPath], $featured->items));
        $this->assertSame([1, 2], [$featured->upCount, $featured->upKnown]);
        $this->assertSame(50, $card->sections[1]->sMaxPity);
    }

    public function testBuildsTheCardOfOneBannerEvenWhenEmptyAndRefusesUnknownOnes(): void
    {
        $builder = $this->createBuilder([]);

        $card = $builder->build(self::profile(), '2');
        $this->assertSame('Featured Weapon Convene', $card->title);
        $this->assertCount(1, $card->sections);
        $this->assertNull($card->playerName);

        foreach (['14', 'nope'] as $banner) {
            try {
                $builder->build(self::profile(), $banner);
                $this->fail('An unknown banner must be refused.');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame(\sprintf('Unknown banner "%s".', $banner), $e->getMessage());
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $builder->buildCard(new GryphlineGameProfile());
    }

    public function testTheExportReadsEveryRowInServerTime(): void
    {
        $builder = $this->createBuilder([1 => [$this->row('2026-07-20 10:01:00', 5, 1304, 'Jinhsi')]]);

        $export = $builder->buildExport(self::profile());
        $banners = iterator_to_array($export->banners);

        $this->assertSame('Etc/GMT-1', $export->timezone?->getName());
        $this->assertCount(13, $banners);
        $this->assertSame(['Jinhsi', true], [$banners['Featured Resonator Convene'][0]['name'], $banners['Featured Resonator Convene'][0]['is_up']]);
        $this->assertSame(['Featured Weapon Convene' => []], iterator_to_array($builder->buildExport(self::profile(), '2')->banners));
        $this->assertFalse($builder->buildExport(self::profile(), '14')->banners->valid());

        $this->expectException(\InvalidArgumentException::class);
        $builder->buildExport(self::profile('other'));
    }
}
