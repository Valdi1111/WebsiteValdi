<?php

namespace App\Tests\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\HoyoverseBundle\Entity\HoyoverseAccount;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Repository\HoyoverseAccountRepository;
use App\HoyoverseBundle\Service\GenshinImpactService;
use App\PerfectworldBundle\Entity\PerfectworldAccount;
use App\PerfectworldBundle\Entity\PerfectworldGameProfile;
use App\PerfectworldBundle\Repository\PerfectworldAccountRepository;
use App\PerfectworldBundle\Service\NevernessToEvernessService;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/gameProfiles through the whole HTTP stack, with the real providers and serializer over accounts held in
 * memory.
 */
class ApiDashboardControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string COOKIE = 'ltoken_v2=v2_secret; ltuid_v2=100000001; ltmid_v2=mid_test';

    protected function setUp(): void
    {
        foreach (['ROLE_USER_GAMES', 'ROLE_USER_HOYOVERSE', 'ROLE_USER_PERFECTWORLD'] as $name) {
            $this->roles[$name] = self::role($name, $name, 'Games');
        }
    }

    private static function withId(object $entity, int $id): object
    {
        (new \ReflectionProperty($entity, 'id'))->setValue($entity, $id);

        return $entity;
    }

    /**
     * @param list<string> $roles roles of the logged-in user, who has an account in both providers
     */
    private function createDashboardClient(array $roles): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $user = $this->createUser($roles);
        $this->logIn($client, $user);

        $hoyoverse = self::withId((new HoyoverseAccount())->setUser($user)->setCookie(self::COOKIE), 1);
        foreach ([10 => true, 11 => false] as $id => $active) {
            $hoyoverse->addGameProfile(self::withId((new HoyoverseGameProfile())
                ->setGameId(GenshinImpactService::GAME_ID)
                ->setGameBiz(GenshinImpactService::GAME_BIZ)
                ->setGameName('Genshin Impact')
                ->setNickname('Traveler')
                ->setActive($active), $id));
        }
        $perfectworld = self::withId((new PerfectworldAccount())->setUser($user)->setPwUid('1')->setToken('pw_secret'), 3);
        $perfectworld->addGameProfile(self::withId((new PerfectworldGameProfile())
            ->setGameId(NevernessToEvernessService::GAME_ID)
            ->setGameBiz(NevernessToEvernessService::GAME_BIZ)
            ->setGameName('Neverness to Everness'), 10));

        foreach ([HoyoverseAccountRepository::class => $hoyoverse, PerfectworldAccountRepository::class => $perfectworld] as $class => $account) {
            $repository = $this->createStub($class);
            $repository->method('findBy')->willReturnCallback(
                static fn (array $criteria): array => $criteria['user'] instanceof User && $criteria['user']->getId() === $user->getId() ? [$account] : [],
            );
            static::getContainer()->set($class, $repository);
        }

        return $client;
    }

    public function testActiveProfilesOfEveryProviderWithTheirAccount(): void
    {
        $client = $this->createDashboardClient(['ROLE_USER_GAMES', 'ROLE_USER_HOYOVERSE', 'ROLE_USER_PERFECTWORLD']);

        $client->request('GET', self::url('games.domain_name', '/api/gameProfiles'));

        $this->assertResponseIsSuccessful();
        $json = self::jsonResponse($client);
        // The suspended profile (11) is left out
        $this->assertSame(
            [['hoyoverse', 1, 10], ['perfectworld', 3, 10]],
            array_map(static fn (array $entry): array => [$entry['provider'], $entry['account']['id'], $entry['profile']['id']], $json),
        );
        [$genshin, $nte] = $json;
        $this->assertSame('Traveler', $genshin['profile']['nickname']);
        $this->assertContains('stamina', $genshin['profile']['status_sections']);
        $this->assertSame([], $nte['profile']['status_sections']);
        // What the settings drawer reads of the account
        $this->assertFalse($genshin['account']['can_redeem_codes']);
        $this->assertArrayNotHasKey('game_profiles', $genshin['account']);
        $this->assertStringNotContainsString('secret', (string) $client->getResponse()->getContent());
    }

    public function testProfilesOfAProviderWithoutTheRoleAreLeftOut(): void
    {
        $client = $this->createDashboardClient(['ROLE_USER_GAMES', 'ROLE_USER_PERFECTWORLD']);

        $client->request('GET', self::url('games.domain_name', '/api/gameProfiles'));

        $this->assertResponseIsSuccessful();
        $this->assertSame(['perfectworld'], array_column(self::jsonResponse($client), 'provider'));
    }

    public function testGamesRoleIsRequired(): void
    {
        $client = $this->createDashboardClient(['ROLE_USER_HOYOVERSE']);

        $client->request('GET', self::url('games.domain_name', '/api/gameProfiles'));

        $this->assertResponseStatusCodeSame(403);
    }
}
