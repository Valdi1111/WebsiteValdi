<?php

namespace App\Tests\GryphlineBundle\Service;

use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\GryphlineBundle\Service\Catalog\AkeCatalog;
use App\GryphlineBundle\Service\PullIcon\AkeDataIconResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * Images of the Endfield items, from the paths of the catalog (see AkeCatalogBuilderTest for how they are chosen).
 */
class AkeDataIconResolverTest extends TestCase
{
    /**
     * @return iterable<string, array{PullItemIconQuery, ?string, ?string}>
     */
    public static function queries(): iterable
    {
        yield 'operator' => [new PullItemIconQuery('chr_0004_pelica', 'Perlica', 'char'), 'https://data.akedata.wiki/public/images/icon.png', 'https://data.akedata.wiki/public/images/portrait.png'];
        yield 'id only' => [new PullItemIconQuery('chr_0004_pelica'), 'https://data.akedata.wiki/public/images/icon.png', 'https://data.akedata.wiki/public/images/portrait.png'];
        yield 'weapon without artwork' => [new PullItemIconQuery('wpn_pistol_0014', itemType: 'weapon'), 'https://data.akedata.wiki/public/images/weapon.png', null];
        yield 'item stored before the images' => [new PullItemIconQuery('wpn_sword_0005', itemType: 'weapon'), null, null];
        yield 'unknown item' => [new PullItemIconQuery('wpn_unknown_0001', itemType: 'weapon'), null, null];
        yield 'without an id' => [new PullItemIconQuery(name: 'Perlica'), null, null];
    }

    #[DataProvider('queries')]
    public function testReadsTheImagesOfTheCatalog(PullItemIconQuery $query, ?string $icon, ?string $preview): void
    {
        $catalog = new AkeCatalog(new ArrayAdapter());
        $catalog->save(['version' => 'v1', 'built_at' => 'now', 'items' => [
            'chr_0004_pelica' => ['id' => 'chr_0004_pelica', 'name' => 'Perlica', 'rarity' => 5, 'type' => 'char', 'icon' => 'public/images/icon.png', 'preview' => 'public/images/portrait.png'],
            'wpn_pistol_0014' => ['id' => 'wpn_pistol_0014', 'name' => 'Howling Guard', 'rarity' => 4, 'type' => 'weapon', 'icon' => 'public/images/weapon.png', 'preview' => null],
            'wpn_sword_0005' => ['id' => 'wpn_sword_0005', 'name' => 'Sundering Steel', 'rarity' => 5, 'type' => 'weapon'],
        ]]);
        $resolver = new AkeDataIconResolver($catalog);

        $this->assertSame($icon, $resolver->resolveUrl(ArknightsEndfieldService::class, $query));
        $this->assertSame($preview, $resolver->resolvePreviewUrl(ArknightsEndfieldService::class, $query));
        $this->assertNull($resolver->resolveUrl(\stdClass::class, $query), 'Another game');
        $this->assertNull(new AkeDataIconResolver(new AkeCatalog(new ArrayAdapter()))->resolveUrl(ArknightsEndfieldService::class, $query), 'No catalog');
    }

    public function testListsTheItemsOfTheCatalog(): void
    {
        $catalog = new AkeCatalog(new ArrayAdapter());
        $catalog->save(['version' => 'v1', 'built_at' => 'now', 'items' => ['chr_0004_pelica' => ['id' => 'chr_0004_pelica', 'name' => 'Perlica', 'rarity' => 5, 'type' => 'char']]]);

        $this->assertEquals([new PullItemIconQuery('chr_0004_pelica', 'Perlica', 'char')], [...new AkeDataIconResolver($catalog)->getCatalogItems(ArknightsEndfieldService::class)]);
        $this->assertSame([], [...new AkeDataIconResolver(new AkeCatalog(new ArrayAdapter()))->getCatalogItems(ArknightsEndfieldService::class)], 'No catalog');
    }
}
