<?php

namespace App\Tests\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Entity\TimelineDate;
use App\GamesBundle\Entity\TimelineEntry;
use App\GamesBundle\Model\Timeline\TimelineItem;
use App\GamesBundle\Model\Timeline\TimelineKind;
use App\GamesBundle\Repository\TimelineEntryRepository;
use App\GryphlineBundle\Entity\GryphlineAccount;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Repository\GryphlineAccountRepository;
use App\GryphlineBundle\Service\ArknightsEndfieldService;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Repository\HoyoverseAccountRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Liip\ImagineBundle\Imagine\Cache\CacheManager;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/timeline through the whole HTTP stack, with the real providers over accounts held in memory.
 */
class ApiTimelineControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    protected function setUp(): void
    {
        foreach (['ROLE_USER_GAMES', 'ROLE_USER_HOYOVERSE', 'ROLE_USER_GRYPHLINE'] as $name) {
            $this->roles[$name] = self::role($name, $name, 'Games');
        }
    }

    private static function withId(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);

        return $entity;
    }

    private static function entry(string $game, int $id, string $name, string $region = ''): TimelineEntry
    {
        return self::withId(new TimelineEntry($game, new TimelineItem(
            TimelineKind::Banner,
            (string) $id,
            $name,
            TimelineDate::fromArray(['at' => '2026-12-16 11:00:00', 'offset' => 8]),
            TimelineDate::fromArray(['at' => '2027-01-05 17:59:59', 'offset' => null]),
            $region,
            TimelineItem::CATEGORY_CHARACTER,
            description: 'The drop rate is higher.',
            featured: [['item_id' => null, 'name' => $name]],
        )), $id);
    }

    /**
     * @param list<string> $roles of a user with two Genshin Impact profiles in Europe, one in America, and one of Endfield
     *
     * @return list<array<string, mixed>>
     */
    private function requestTimeline(array $roles): array
    {
        $client = $this->createClientWithoutDatabase();
        $user = $this->createUser($roles);
        $this->logIn($client, $user);

        $hoyoverse = self::withId((new HoyoverseAccount())->setUser($user)->setCookie('ltoken_v2=x; ltuid_v2=1; ltmid_v2=x'), 1);
        foreach ([10 => 'os_euro', 11 => 'os_usa', 12 => 'os_euro'] as $id => $region) {
            $hoyoverse->addGameProfile(self::withId((new HoyoverseGameProfile())
                ->setGameId(GenshinImpactService::GAME_ID)->setGameBiz(GenshinImpactService::GAME_BIZ)->setGameName('Genshin Impact')
                ->setRegion($region)->updateParsedRegion()->updateParsedTimezone()->setIconUrl('https://icons.example/gi.png')->setActive(true), $id));
        }
        $gryphline = self::withId((new GryphlineAccount())->setUser($user)->setAccountToken('x'), 2);
        $gryphline->addGameProfile(self::withId((new GryphlineGameProfile())
            ->setGameId(ArknightsEndfieldService::GAME_ID)->setGameBiz(ArknightsEndfieldService::GAME_BIZ)->setGameName('Arknights: Endfield')
            ->setRegion('us')->updateParsedRegion()->updateParsedTimezone()->setActive(true), 20));
        foreach ([HoyoverseAccountRepository::class => $hoyoverse, GryphlineAccountRepository::class => $gryphline] as $class => $account) {
            $repository = $this->createStub($class);
            $repository->method('findBy')->willReturnCallback(
                static fn (array $criteria): array => $criteria['user'] instanceof User && $criteria['user']->getId() === $user->getId() ? [$account] : [],
            );
            static::getContainer()->set($class, $repository);
        }

        $stored = [self::entry('gi', 1, 'Anastasya, Danica'), self::entry('ake', 2, 'Asia', 'SEA'), self::entry('ake', 3, 'America', 'US_EU')];
        $repository = $this->createStub(TimelineEntryRepository::class);
        $repository->method('findEndingAfter')->willReturnCallback(
            static fn (array $games): array => array_values(array_filter($stored, static fn (TimelineEntry $entry): bool => in_array($entry->getGame(), $games, true))),
        );
        static::getContainer()->set(TimelineEntryRepository::class, $repository);

        // Every image is there
        $images = $this->createStub(CacheManager::class);
        $images->method('isStored')->willReturn(true);
        $images->method('getBrowserPath')->willReturnCallback(static fn (string $path, string $filter): string => "/$filter/$path");
        static::getContainer()->set('liip_imagine.cache.manager', $images);

        $client->request('GET', self::url('games.domain_name', '/api/timeline'));
        $this->assertResponseIsSuccessful();

        return self::jsonResponse($client);
    }

    public function testOneTimelinePerGameAndServerAtTheTimeOfTheServer(): void
    {
        $timelines = $this->requestTimeline(['ROLE_USER_GAMES', 'ROLE_USER_HOYOVERSE', 'ROLE_USER_GRYPHLINE']);

        $this->assertSame([['gi', 'EU'], ['gi', 'NA'], ['ake', 'US_EU']], array_map(static fn (array $timeline): array => [$timeline['game'], $timeline['region']], $timelines));
        $this->assertSame([['hoyoverse:10', 'hoyoverse:12'], ['hoyoverse:11'], ['gryphline:20']], array_column($timelines, 'profiles'));
        $featured = $timelines[0]['entries'][0]['featured'];
        $this->assertSame(['Anastasya, Danica'], array_column($featured, 'name'));
        $this->assertStringContainsString('/games_pull_item_icon/', $featured[0]['icon_url']);
        $this->assertStringContainsString('/games_pull_item_preview/', $featured[0]['preview_url']);
        unset($timelines[0]['entries'][0]['featured']);
        $this->assertSame([
            'id' => 1,
            'kind' => 'banner',
            'category' => 'character',
            'name' => 'Anastasya, Danica',
            'label' => null,
            'start_at' => '2026-12-16T11:00:00+08:00',
            'end_at' => '2027-01-05T17:59:59+01:00',
            'image_url' => null,
            'description' => 'The drop rate is higher.',
        ], $timelines[0]['entries'][0]);
        $this->assertSame('2027-01-05T17:59:59-05:00', $timelines[1]['entries'][0]['end_at']);
        $this->assertSame('https://icons.example/gi.png', $timelines[0]['icon_url']);
    }

    public function testAnEntryOfAnotherServerIsLeftOut(): void
    {
        $timelines = $this->requestTimeline(['ROLE_USER_GAMES', 'ROLE_USER_GRYPHLINE']);

        $this->assertSame([['America']], array_map(static fn (array $timeline): array => array_column($timeline['entries'], 'name'), $timelines), 'Only the provider of the role');
    }

    public function testTheRoleOfTheGamesIsNeeded(): void
    {
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser([]));
        $client->request('GET', self::url('games.domain_name', '/api/timeline'));

        $this->assertResponseStatusCodeSame(403);
    }
}
