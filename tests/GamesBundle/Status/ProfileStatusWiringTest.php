<?php

namespace App\Tests\GamesBundle\Status;

use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Status\GameProfileStatusCollector;
use App\GamesBundle\Service\Status\LiveReadHttpClient;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\PerfectworldBundle\Entity\PerfectworldGameProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The profile status layer as the container builds it: providers, games and sections of the real bundles.
 */
class ProfileStatusWiringTest extends KernelTestCase
{
    public function testProvidersFollowTheGamesTabs(): void
    {
        self::bootKernel();

        $registry = static::getContainer()->get(GameProfileRegistry::class);

        $this->assertSame(['hoyoverse', 'gryphline', 'perfectworld', 'elementagames', 'kurogames'], array_keys($registry->getProviders()));
    }

    /**
     * Every game service gets a descriptor from its provider; a new one must be given a slug on purpose (a derived
     * slug fails here), and no slug or alias may be shared by two games.
     */
    public function testEveryGameHasItsOwnSlug(): void
    {
        self::bootKernel();

        $slugs = [];
        $names = [];
        foreach (static::getContainer()->get(GameProfileRegistry::class)->getGames() as $game) {
            $slugs[$game->provider][$game->gameBiz] = $game->slug;
            array_push($names, $game->slug, ...$game->aliases);
        }

        array_walk($slugs, static fn (array &$games): bool => ksort($games));

        $this->assertSame([
            'hoyoverse' => ['bh3_global' => 'hi3', 'hk4e_global' => 'gi', 'hkrpg_global' => 'hsr', 'nap_global' => 'zzz', 'nxx_global' => 'tot'],
            'gryphline' => ['endfield' => 'ake'],
            'perfectworld' => ['nte' => 'nte'],
            'elementagames' => ['sp' => 'sp'],
            'kurogames' => ['wuwa' => 'ww'],
        ], $slugs);
        $this->assertSame(array_unique($names), $names, 'slugs and aliases are unique across providers');
    }

    /**
     * The server, not the time zone of the reminders: the two differ for Endfield, and in summer for every game.
     */
    #[DataProvider('provideServerTimezones')]
    public function testServerTimezoneOfAProfile(string $provider, GameProfileInterface $profile, string $expected): void
    {
        self::bootKernel();

        $timezone = static::getContainer()->get(GameProfileRegistry::class)->getProviders()[$provider]->getServerTimezone($profile);

        $this->assertSame($expected, new \DateTimeImmutable('2027-07-01 12:00:00 UTC')->setTimezone($timezone)->format('P'));
    }

    /**
     * @return iterable<string, array{string, GameProfileInterface, string}>
     */
    public static function provideServerTimezones(): iterable
    {
        yield 'HoYoverse, Europe' => ['hoyoverse', new HoyoverseGameProfile()->setGameBiz('hk4e_global')->setRegion('os_euro'), '+01:00'];
        yield 'HoYoverse, Asia' => ['hoyoverse', new HoyoverseGameProfile()->setGameBiz('hk4e_global')->setRegion('os_asia'), '+08:00'];
        yield 'Endfield, Europe on the American server' => ['gryphline', new GryphlineGameProfile()->setGameBiz('endfield')->setParsedTimezone('US_EU'), '-05:00'];
        yield 'Wuthering Waves, Europe' => ['kurogames', new KurogamesGameProfile()->setGameBiz('wuwa')->setRegion('Europe'), '+01:00'];
        yield 'Neverness to Everness, Europe' => ['perfectworld', new PerfectworldGameProfile()->setGameBiz('nte')->setParsedTimezone('Etc/GMT-1'), '+01:00'];
        yield 'Silver Palace, America' => ['elementagames', new ElementagamesGameProfile()->setGameBiz('sp')->setParsedTimezone('Etc/GMT+5'), '-05:00'];
    }

    public function testSectionsInDisplayOrder(): void
    {
        self::bootKernel();

        $collector = static::getContainer()->get(GameProfileStatusCollector::class);

        $this->assertSame(
            ['stamina', 'dailies', 'weeklies', 'expeditions', 'realm_currency', 'shop_status', 'check_in', 'endgames'],
            array_keys($collector->getSections())
        );
        // Endgames cost one battle record call per mode: not in the compact view
        $this->assertSame(
            ['stamina', 'dailies', 'weeklies', 'expeditions', 'realm_currency', 'shop_status', 'check_in'],
            $collector->getSummarySectionKeys()
        );
    }

    /**
     * Section icons start the labels of games:status: an emoji made wide by the variation selector U+FE0F (🗓️, ⚔️)
     * is counted one column narrow by the console tables and runs into the label.
     */
    public function testSectionIconsAreWideWithoutVariationSelector(): void
    {
        self::bootKernel();

        foreach (static::getContainer()->get(GameProfileStatusCollector::class)->getSections() as $key => $section) {
            $this->assertStringNotContainsString("\u{FE0F}", $section->getIcon(), sprintf('Icon of the "%s" section', $key));
            $this->assertSame(1, mb_strlen($section->getIcon()), sprintf('Icon of the "%s" section', $key));
        }
    }

    /**
     * The clients that read the live data: a page that waits for them must not wait for their retries.
     */
    #[TestWith(['hoyoverse.hoyolab.client'])]
    #[TestWith(['gryphline.as.client'])]
    #[TestWith(['gryphline.skport.client'])]
    public function testLiveDataClientsAreLimitedWhileAPageWaits(string $client): void
    {
        self::bootKernel();

        $this->assertInstanceOf(LiveReadHttpClient::class, static::getContainer()->get($client));
    }
}
