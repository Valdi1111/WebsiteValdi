<?php

namespace App\Tests\GamesBundle\Command;

use App\GamesBundle\Command\PullIconsWarmupCommand;
use App\GamesBundle\Model\Game\PullItemIconQuery;
use App\GamesBundle\Model\Game\PullItemIconResolverInterface;
use App\GamesBundle\Model\Game\RarityConfig;
use App\GamesBundle\Model\Profile\GameProfileProviderInterface;
use App\GamesBundle\Model\Pull\Card\PullCardBuilderInterface;
use App\GamesBundle\Model\Pull\PullExport;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Pull\Card\PullCardBuilderRegistry;
use App\GamesBundle\Service\PullImageWarmup;
use App\GamesBundle\Service\PullItemIconPathCodec;
use App\GamesBundle\Service\PullItemIconResolverManager;
use App\GamesBundle\Service\PullItemIconUrlBuilder;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Service\GenshinImpactService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * games:pulls:warmup-icons over two Genshin profiles, an Endfield one and one of a game without images, with an operator
 * that only the catalog has and the real path rules; LiipImagine's FilterService is a stub that records its calls.
 */
class PullIconsWarmupCommandTest extends TestCase
{
    private const string FURINA = 'hk4e_global/name/character/RnVyaW5h.webp';
    private const string JEAN = 'hk4e_global/name/character/SmVhbg.webp';
    private const string PERLICA = 'endfield/id/character/chr_0004_pelica.webp';
    private const string CHEN = 'endfield/id/character/chr_0005_chen.webp';

    /** @var array<string, true> "path:filter" already cached */
    private array $cachedImages = [];

    /** @var array<string, string> path => error message */
    private array $brokenImages = [];

    /** @var list<array{string, string, bool}> path, filter and force of every warmUpCache() call */
    private array $warmUps = [];

    private function tester(): CommandTester
    {
        $genshin = [self::profile(new HoyoverseGameProfile(), 1, GenshinImpactService::GAME_BIZ), self::profile(new HoyoverseGameProfile(), 2, GenshinImpactService::GAME_BIZ), self::profile(new HoyoverseGameProfile(), 3, 'bh3_global')];
        $endfield = [self::profile(new GryphlineGameProfile(), 1, ArknightsEndfieldService::GAME_BIZ)];

        $providers = [];
        $repositories = [];
        foreach ([HoyoverseGameProfile::class => $genshin, GryphlineGameProfile::class => $endfield] as $class => $profiles) {
            $provider = $this->createStub(GameProfileProviderInterface::class);
            $provider->method('getProfileClass')->willReturn($class);
            $providers[] = $provider;
            $repositories[$class] = $this->createStub(EntityRepository::class);
            $repositories[$class]->method('findAll')->willReturn($profiles);
        }
        $registry = $this->createStub(GameProfileRegistry::class);
        $registry->method('getProviders')->willReturn($providers);
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturnCallback(static fn (string $class): EntityRepository => $repositories[$class]);

        $furina = ['name' => 'Furina', 'item_id' => null, 'item_type' => 'Character', 'origin' => 'recorded'];
        $jean = ['name' => 'Jean'] + $furina;
        $builders = $this->createStub(PullCardBuilderRegistry::class);
        $builders->method('find')->willReturnMap([
            [$genshin[0], $this->builder(['Character Event Wish' => [$furina, $furina], 'Standard Wish' => [$jean]])],
            [$genshin[1], $this->builder(['Character Event Wish' => [['name' => 'Unknown', 'origin' => 'filler'] + $furina, $furina]])],
            [$genshin[2], null],
            [$endfield[0], $this->builder(['Special Headhunting' => [
                ['name' => 'Perlica', 'item_id' => 'chr_0004_pelica', 'item_type' => 'char', 'origin' => 'recorded'],
                ['name' => 'Headhunting Dossier', 'item_id' => null, 'item_type' => 'char', 'origin' => 'recorded', 'bonus_label' => 'Headhunting Dossier'],
            ]])],
        ]);

        $resolver = new class implements PullItemIconResolverInterface {
            public static function getSupportedGameServices(): array
            {
                return [GenshinImpactService::class => 100, ArknightsEndfieldService::class => 100];
            }

            public function getCatalogItems(string $gameService): iterable
            {
                return $gameService === ArknightsEndfieldService::class
                    ? [new PullItemIconQuery('chr_0004_pelica', 'Perlica', 'char'), new PullItemIconQuery('chr_0005_chen', 'Chen Qianyu', 'char')]
                    : [];
            }

            public function resolveUrl(string|object $gameService, PullItemIconQuery $query): ?string
            {
                return null;
            }
        };
        $resolverManager = new PullItemIconResolverManager([$resolver]);

        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter, ?string $cacheResolver, bool $forced): bool {
            $this->assertNull($cacheResolver);
            $this->warmUps[] = [$path, $filter, $forced];
            if (isset($this->brokenImages[$path])) {
                throw new NotLoadableException($this->brokenImages[$path]);
            }

            return $forced || !isset($this->cachedImages["$path:$filter"]);
        });

        $warmup = new PullImageWarmup(
            $registry,
            $builders,
            $resolverManager,
            new PullItemIconUrlBuilder($this->createStub(CacheManager::class), new PullItemIconPathCodec(), $resolverManager),
            $filterService,
            $entityManager,
            $this->createStub(MessageBusInterface::class),
            new MockClock(),
            new NullLogger(),
        );

        return new CommandTester(new PullIconsWarmupCommand($warmup, $resolverManager, $filterService));
    }

    private static function profile(HoyoverseGameProfile|GryphlineGameProfile $profile, int $id, string $gameBiz): HoyoverseGameProfile|GryphlineGameProfile
    {
        (new \ReflectionProperty($profile, 'id'))->setValue($profile, $id);

        return $profile->setGameBiz($gameBiz);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $banners
     */
    private function builder(array $banners): PullCardBuilderInterface
    {
        $builder = $this->createStub(PullCardBuilderInterface::class);
        $builder->method('buildExport')->willReturnCallback(
            fn (): PullExport => new PullExport('Game', null, $this->createStub(RarityConfig::class), null, (static fn (): \Generator => yield from $banners)()),
        );

        return $builder;
    }

    public function testGeneratesBothImagesOfEachDistinctItem(): void
    {
        $this->cachedImages[self::JEAN.':games_pull_item_icon'] = true;
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        // One path per item, whatever the number of pulls and profiles; none for unknown pulls and gifts without an item
        $this->assertSame([
            [self::PERLICA, 'games_pull_item_icon', false],
            [self::PERLICA, 'games_pull_item_preview', false],
            [self::CHEN, 'games_pull_item_icon', false],
            [self::CHEN, 'games_pull_item_preview', false],
            [self::FURINA, 'games_pull_item_icon', false],
            [self::FURINA, 'games_pull_item_preview', false],
            [self::JEAN, 'games_pull_item_icon', false],
            [self::JEAN, 'games_pull_item_preview', false],
        ], $this->warmUps);
        $this->assertStringContainsString('4 item(s), filter(s) games_pull_item_icon, games_pull_item_preview: 7 image(s) generated, 1 already cached, 0 error(s).', self::display($tester));
    }

    public function testOneFilterOfOneGameAgain(): void
    {
        $this->cachedImages[self::PERLICA.':games_pull_item_icon'] = true;
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--filter' => ['games_pull_item_icon'], '--game' => 'endfield', '--force' => true]));
        $this->assertSame([[self::PERLICA, 'games_pull_item_icon', true], [self::CHEN, 'games_pull_item_icon', true]], $this->warmUps);
        $this->assertStringContainsString('2 image(s) generated, 0 already cached', self::display($tester));
    }

    public function testAMissingImageDoesNotStopTheOthers(): void
    {
        $this->brokenImages[self::FURINA] = 'No image could be downloaded.';
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--filter' => ['games_pull_item_icon']]));
        $this->assertCount(4, $this->warmUps);
        $display = self::display($tester);
        $this->assertStringContainsString('Furina '.self::FURINA.' games_pull_item_icon No image could be downloaded.', $display);
        $this->assertStringContainsString('3 image(s) generated', $display);
    }

    public function testRefusesAnUnknownFilterAndAGameWithoutImages(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::INVALID, $tester->execute(['--filter' => ['books_thumb']]));
        $this->assertStringContainsString('Unknown filter "books_thumb": use games_pull_item_icon or games_pull_item_preview.', self::display($tester));
        $this->assertSame(Command::INVALID, $tester->execute(['--game' => 'bh3_global']));
        $this->assertStringContainsString('The pulls of the game "bh3_global" have no images.', self::display($tester));
        $this->assertSame([], $this->warmUps);
    }

    /**
     * The output on one line, without the wrapping of the terminal.
     */
    private static function display(CommandTester $tester): string
    {
        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }
}
