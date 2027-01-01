<?php

namespace App\Tests\KurogamesBundle\Service\PullIcon;

use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Model\Game\PullItemPreviewResolverInterface;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\KurogamesBundle\Service\Catalog\WwCatalog;
use App\KurogamesBundle\Service\PullIcon\WwNanokaIconResolver;
use App\KurogamesBundle\Service\WutheringWavesService;
use App\Tests\KurogamesBundle\Service\Catalog\WwCatalogFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class WwNanokaIconResolverTest extends TestCase
{
    private const string IMAGES = 'https://static.nanoka.cc/assets/ww/UIResources/Common/Image/';

    private WwNanokaIconResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new WwNanokaIconResolver(WwCatalogFixture::builtCatalog(new ArrayAdapter()));
    }

    public function testItResolvesWutheringWavesWithThePreview(): void
    {
        $this->assertInstanceOf(PullItemPreviewResolverInterface::class, $this->resolver);
        $this->assertSame([WutheringWavesService::class => 100], WwNanokaIconResolver::getSupportedGameServices());
    }

    public function testResonatorGetsItsRoundIconAndItsSplashArt(): void
    {
        $query = PullItemIconQuery::fromPullRow(['item_id' => 1403, 'name' => 'Aalto', 'item_type' => 'resonator', 'rarity' => 4]);

        $this->assertSame(self::IMAGES.'IconRoleHeadCircle256/T_IconRoleHeadCircle256_12_UI.webp', $this->resolver->resolveUrl(WutheringWavesService::class, $query));
        $this->assertSame(self::IMAGES.'PixActivity/T_ActivityRoleQiushui.webp', $this->resolver->resolvePreviewUrl(WutheringWavesService::class, $query));
    }

    public function testListsTheItemsOfTheCatalogByGameId(): void
    {
        $items = [...$this->resolver->getCatalogItems(WutheringWavesService::class)];

        $this->assertCount(12, $items);
        $this->assertContainsEquals(new PullItemIconQuery('1403', 'Aalto', 'resonator'), $items);
    }

    public function testWeaponPreviewsItsIcon(): void
    {
        $query = new PullItemIconQuery(itemId: '21050116', itemType: 'weapon');

        $this->assertSame(self::IMAGES.'IconWeapon/T_IconWeapon21050116_UI.webp', $this->resolver->resolveUrl(WutheringWavesService::class, $query));
        $this->assertSame(self::IMAGES.'IconWeapon/T_IconWeapon21050116_UI.webp', $this->resolver->resolvePreviewUrl(WutheringWavesService::class, $query));
    }

    public function testGameServiceInstanceIsAccepted(): void
    {
        $service = $this->createStub(WutheringWavesService::class);

        $this->assertNotNull($this->resolver->resolveUrl($service, new PullItemIconQuery(itemId: '1610')));
    }

    /**
     * @return iterable<string, array{class-string, PullItemIconQuery}>
     */
    public static function unresolvedProvider(): iterable
    {
        yield 'unknown id' => [WutheringWavesService::class, new PullItemIconQuery(itemId: '9999')];
        yield 'no id' => [WutheringWavesService::class, new PullItemIconQuery(name: 'Aalto', itemType: 'resonator')];
        yield 'not a number' => [WutheringWavesService::class, new PullItemIconQuery(itemId: 'chr_0003')];
        yield 'too long for an id' => [WutheringWavesService::class, new PullItemIconQuery(itemId: '99999999999999999999')];
        yield 'other game' => [GenshinImpactService::class, new PullItemIconQuery(itemId: '1403')];
    }

    /**
     * @param class-string $gameService
     */
    #[DataProvider('unresolvedProvider')]
    public function testUnknownItemsHaveNoImage(string $gameService, PullItemIconQuery $query): void
    {
        $this->assertNull($this->resolver->resolveUrl($gameService, $query));
        $this->assertNull($this->resolver->resolvePreviewUrl($gameService, $query));
    }

    public function testResonatorWithoutSplashArtHasNoPreviewUrl(): void
    {
        $catalog = new WwCatalog(new ArrayAdapter());
        new WwCatalogFixture([WwCatalogFixture::NANOKA.'ww/3.8/en/character/1403.json' => null])->updater($catalog)->update();
        $resolver = new WwNanokaIconResolver($catalog);
        $query = new PullItemIconQuery(itemId: '1403');

        $this->assertNotNull($resolver->resolveUrl(WutheringWavesService::class, $query));
        // Null lets the preview fall back to the icon source
        $this->assertNull($resolver->resolvePreviewUrl(WutheringWavesService::class, $query));
    }

    public function testCatalogNotBuiltYetHasNoImage(): void
    {
        $resolver = new WwNanokaIconResolver(new WwCatalog(new ArrayAdapter()));

        $this->assertNull($resolver->resolveUrl(WutheringWavesService::class, new PullItemIconQuery(itemId: '1403')));
    }
}
