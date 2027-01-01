<?php

namespace App\Tests\ElementagamesBundle\Service\PullIcon;

use App\ElementagamesBundle\Service\Catalog\SpCatalog;
use App\ElementagamesBundle\Service\PullIcon\SpEvernessIconResolver;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Service\PullItemIconPathCodec;
use App\GamesBundle\Service\PullItemIconResolverManager;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\Tests\ElementagamesBundle\Fixtures\SpCatalogFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class SpEvernessIconResolverTest extends KernelTestCase
{
    private const string IMAGES = 'https://api.everness.info/sp/UI/Common/Atlas/Icon/Character/';

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function knownItems(): iterable
    {
        yield 'character' => ['Alf', 'CharacterHead/icon_character_head_1004', 'GachaResultCharacter/T_CharacterPortrait_1004'];
        yield 'Motive' => ['The Coin Mystery', 'CharacterWeapon/T_Icon_CharacterWeapon_12031001', 'Bg/T_Icon_CharacterWeapon_BG_12031001'];
        yield 'name of the pull records, unknown to the source' => ['Cinderella', 'CharacterHead/icon_character_head_1501', 'GachaResultCharacter/T_CharacterPortrait_1501'];
        yield 'name shared by two Motives' => ['The Lucidity Mystery', 'CharacterWeapon/T_Icon_CharacterWeapon_12041002', 'Bg/T_Icon_CharacterWeapon_BG_12041002'];
        yield 'other case and spaces' => [' the coin mystery ', 'CharacterWeapon/T_Icon_CharacterWeapon_12031001', 'Bg/T_Icon_CharacterWeapon_BG_12031001'];
    }

    #[DataProvider('knownItems')]
    public function testItemsAreFoundByName(string $name, string $icon, string $preview): void
    {
        $resolver = new SpEvernessIconResolver(SpCatalogFixture::builtCatalog());
        $query = PullItemIconQuery::fromPullRow(['item_id' => null, 'name' => $name, 'item_type' => 'Character', 'rarity' => 4]);

        self::assertSame(self::IMAGES.$icon.'.webp', $resolver->resolveUrl(SilverPalaceService::class, $query));
        self::assertSame(self::IMAGES.$preview.'.webp', $resolver->resolvePreviewUrl(SilverPalaceService::class, $query));
    }

    public function testListsTheItemsByTheNamesOfThePullRecords(): void
    {
        $items = new SpEvernessIconResolver(SpCatalogFixture::builtCatalog())->getCatalogItems(SilverPalaceService::class);

        $names = array_map(static fn (PullItemIconQuery $item): string => $item->itemType.' '.$item->name, [...$items]);
        self::assertContains('motive The Coin Mystery', $names);
        self::assertContains('character Alf', $names);
        self::assertContains('character Cinderella', $names, 'The source has another name for her');
    }

    public function testUnknownItemsHaveNoImage(): void
    {
        $resolver = new SpEvernessIconResolver(SpCatalogFixture::builtCatalog());

        self::assertNull($resolver->resolveUrl(SilverPalaceService::class, new PullItemIconQuery(name: 'Nobody')));
        self::assertNull($resolver->resolvePreviewUrl(SilverPalaceService::class, new PullItemIconQuery(name: 'Nobody')));
        self::assertNull($resolver->resolveUrl(SilverPalaceService::class, new PullItemIconQuery()));
        self::assertNull($resolver->resolveUrl(GenshinImpactService::class, new PullItemIconQuery(name: 'Alf')));
    }

    public function testNoItemIsKnownBeforeTheFirstUpdate(): void
    {
        $resolver = new SpEvernessIconResolver(new SpCatalog(new ArrayAdapter()));

        self::assertNull($resolver->resolveUrl(SilverPalaceService::class, new PullItemIconQuery(name: 'Alf')));
        self::assertNull($resolver->resolveUrl(SilverPalaceService::class, new PullItemIconQuery(name: 'Cinderella')));
    }

    /**
     * The image paths of the pulls page carry the name: it must reach the resolver of the container unchanged.
     */
    public function testTheImagePathOfAPullReachesTheResolver(): void
    {
        $container = static::getContainer();
        $container->set(SpCatalog::class, SpCatalogFixture::builtCatalog());
        $codec = new PullItemIconPathCodec();

        $path = $codec->encode(SilverPalaceService::GAME_BIZ, PullItemIconQuery::fromPullRow(['item_id' => null, 'name' => 'Cinderella', 'item_type' => 'Character']));
        $decoded = $codec->decode((string) $path);

        self::assertNotNull($decoded);
        self::assertSame(
            [self::IMAGES.'CharacterHead/icon_character_head_1501.webp'],
            $container->get(PullItemIconResolverManager::class)->resolveCandidateUrlsByGameBiz($decoded['gameBiz'], $decoded['query']),
        );
    }
}
