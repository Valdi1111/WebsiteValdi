<?php

namespace App\Tests\ElementagamesBundle\Status;

use App\CoreBundle\Entity\User;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Entity\ElementagamesGameProfile;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Repository\ElementagamesGameProfileRepository;
use App\ElementagamesBundle\Service\SilverPalaceService;
use App\ElementagamesBundle\Status\ElementagamesProfileProvider;
use App\GamesBundle\Model\Game\GameAccountInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Elementa Games adapter of the profile status layer, with the real Silver Palace service and stubbed repositories.
 */
class ElementagamesProfileProviderTest extends TestCase
{
    private const string NOW = '2026-12-18 12:00:00 UTC';

    private SilverPalaceService $game;

    protected function setUp(): void
    {
        $this->game = new SilverPalaceService(new NullLogger());
    }

    /**
     * @param list<ElementagamesAccount> $accounts accounts the account repository returns, in that order
     */
    private function createProvider(array $accounts = [], ?ElementagamesGameProfile $found = null): ElementagamesProfileProvider
    {
        $accountRepository = $this->createStub(ElementagamesAccountRepository::class);
        $accountRepository->method('findBy')->willReturn($accounts);
        $profileRepository = $this->createStub(ElementagamesGameProfileRepository::class);
        $profileRepository->method('find')->willReturn($found);
        $game = $this->game;

        return new ElementagamesProfileProvider(
            $accountRepository,
            $profileRepository,
            new ServiceLocator([SilverPalaceService::GAME_BIZ => static fn (): SilverPalaceService => $game]),
            new MockClock(new \DateTimeImmutable(self::NOW)),
        );
    }

    private static function createUser(int $id): User
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }

    /**
     * @param list<ElementagamesGameProfile> $profiles
     */
    private static function createAccount(int $id, User $user, array $profiles = []): ElementagamesAccount
    {
        $account = (new ElementagamesAccount())->setUser($user);
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, $id);
        foreach ($profiles as $profile) {
            $account->addGameProfile($profile);
        }

        return $account;
    }

    private static function createProfile(?int $id, bool $active = true, string $gameBiz = SilverPalaceService::GAME_BIZ): ElementagamesGameProfile
    {
        $profile = (new ElementagamesGameProfile())->setActive($active)->setGameBiz($gameBiz)->setGameId(SilverPalaceService::GAME_ID)->setGameUid('97800000' . $id);
        (new \ReflectionProperty(ElementagamesGameProfile::class, 'id'))->setValue($profile, $id);

        return $profile;
    }

    public function testKeyAndProfileClass(): void
    {
        $provider = $this->createProvider();

        self::assertSame('elementagames', $provider->getKey());
        self::assertSame(ElementagamesGameProfile::class, $provider->getProfileClass());
        self::assertSame(['pulls_reminder'], array_column($provider->getSettings(), 'key'));
    }

    public function testSilverPalaceIsDescribedWithItsSlugAndAliases(): void
    {
        $game = $this->createProvider()->describe(self::createProfile(7));

        self::assertNotNull($game);
        self::assertSame('elementagames', $game->provider);
        self::assertSame('sp', $game->gameBiz);
        self::assertSame('sp', $game->slug);
        self::assertSame('Silver Palace', $game->name);
        self::assertSame(['silver-palace', 'silverpalace'], $game->aliases);
        self::assertTrue($game->matches('SP'));
        self::assertTrue($game->matches('silver-palace'));
        self::assertTrue($game->matches('silverpalace'));
    }

    public function testAnUnknownGameIsNotDescribed(): void
    {
        self::assertNull($this->createProvider()->describe(self::createProfile(7, gameBiz: 'unknown')));
    }

    public function testFindProfilesOfReturnsTheActiveProfilesInOrder(): void
    {
        $user = self::createUser(1);
        $accounts = [
            self::createAccount(2, $user, [self::createProfile(5), self::createProfile(3, active: false)]),
            self::createAccount(1, $user, [self::createProfile(9), self::createProfile(2)]),
        ];

        $profiles = $this->createProvider($accounts)->findProfilesOf($user);

        self::assertSame([2, 9, 5], array_map(static fn (ElementagamesGameProfile $profile): ?int => $profile->getId(), $profiles));
    }

    public function testFindProfileOfChecksTheOwner(): void
    {
        $profile = self::createProfile(7);
        self::createAccount(1, self::createUser(1), [$profile]);
        $provider = $this->createProvider(found: $profile);

        self::assertSame($profile, $provider->findProfileOf(self::createUser(1), 7));
        self::assertNull($provider->findProfileOf(self::createUser(2), 7));
    }

    public function testTheContextHasNoGameApiData(): void
    {
        $profile = self::createProfile(7);
        self::createAccount(1, self::createUser(1), [$profile]);

        $context = $this->createProvider()->createContext($profile);

        self::assertSame('elementagames:7', (string) $context->ref);
        self::assertSame($this->game, $context->gameService);
        self::assertNull($context->accountData);
    }

    public function testARefusedSessionIsAProblem(): void
    {
        $account = self::createAccount(1, self::createUser(1))
            ->setTokenRefreshFailed(true)
            ->setTokenExpiresAt(new \DateTimeImmutable(self::NOW)->modify('+20 days'));

        $health = $this->createProvider()->getAccountHealth($account);

        self::assertFalse($health->ok);
        self::assertSame('The Elementa Games session is no longer valid: log in again on the site.', $health->problem);
    }

    public function testAnExpiredSessionIsAProblem(): void
    {
        $account = self::createAccount(1, self::createUser(1))
            ->setTokenExpiresAt(new \DateTimeImmutable(self::NOW)->modify('-1 second'));

        $health = $this->createProvider()->getAccountHealth($account);

        self::assertFalse($health->ok);
        self::assertSame('The Elementa Games session has expired: log in again on the site.', $health->problem);
    }

    public function testTheExpiryIsComparedAsAnInstant(): void
    {
        // 12:30 in Rome is 11:30 UTC: expired at 12:00 UTC
        $account = self::createAccount(1, self::createUser(1))
            ->setTokenExpiresAt(new \DateTimeImmutable('2026-12-18 12:30:00', new \DateTimeZone('Europe/Rome')));

        self::assertFalse($this->createProvider()->getAccountHealth($account)->ok);
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function provideHealthyExpiries(): iterable
    {
        yield 'unknown expiry' => [null];
        yield 'expires now' => ['+0 seconds'];
        yield 'expires in 30 days' => ['+30 days'];
    }

    #[DataProvider('provideHealthyExpiries')]
    public function testALiveSessionIsOk(?string $offset): void
    {
        $account = self::createAccount(1, self::createUser(1))
            ->setTokenExpiresAt($offset !== null ? new \DateTimeImmutable(self::NOW)->modify($offset) : null);

        $health = $this->createProvider()->getAccountHealth($account);

        self::assertTrue($health->ok);
        self::assertNull($health->problem);
    }

    public function testASessionThatEndsSoonIsOkWithAWarning(): void
    {
        $account = self::createAccount(1, self::createUser(1))
            ->setTokenExpiresAt(new \DateTimeImmutable(self::NOW)->modify('+3 days'));

        $health = $this->createProvider()->getAccountHealth($account);

        self::assertTrue($health->ok);
        self::assertSame('The Elementa Games session expires in 3 days: log in again on the site.', $health->warning);
    }

    public function testTheAccountOfAnotherProviderIsOk(): void
    {
        self::assertTrue($this->createProvider()->getAccountHealth($this->createStub(GameAccountInterface::class))->ok);
    }
}
