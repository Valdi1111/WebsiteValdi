<?php

namespace App\Tests\KurogamesBundle\Status;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Game\HasDailiesInterface;
use App\GamesBundle\Model\Game\HasStaminaInterface;
use App\GamesBundle\Model\Game\HasWeekliesInterface;
use App\GamesBundle\Model\Profile\ProfileSetting;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Model\Game\GameInterface;
use App\KurogamesBundle\Model\Game\HasCodeNotificationsInterface;
use App\KurogamesBundle\Model\RuntimeAccountData;
use App\KurogamesBundle\Repository\KurogamesAccountRepository;
use App\KurogamesBundle\Repository\KurogamesGameProfileRepository;
use App\KurogamesBundle\Service\WutheringWavesService;
use App\KurogamesBundle\Status\KurogamesProfileProvider;
use App\KurogamesBundle\Status\KurogamesProfileSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Kuro Games adapter of the profile status layer, around stubbed repositories (no database).
 */
class KurogamesProfileProviderTest extends TestCase
{
    /**
     * @param list<KurogamesAccount> $accounts
     */
    private function createProvider(array $accounts = []): KurogamesProfileProvider
    {
        $accountRepository = $this->createStub(KurogamesAccountRepository::class);
        $accountRepository->method('findBy')->willReturn($accounts);

        $game = new WutheringWavesService(new NullLogger());

        return new KurogamesProfileProvider(
            $accountRepository,
            $this->createStub(KurogamesGameProfileRepository::class),
            new ServiceLocator([WutheringWavesService::GAME_BIZ => static fn (): WutheringWavesService => $game]),
        );
    }

    public function testDescribesWutheringWaves(): void
    {
        $provider = $this->createProvider();

        $this->assertSame('kurogames', $provider->getKey());
        $this->assertSame(KurogamesGameProfile::class, $provider->getProfileClass());

        $games = $provider->getGames();
        $this->assertCount(1, $games);
        $game = array_values($games)[0];
        $this->assertSame('wuwa', $game->gameBiz);
        $this->assertSame('ww', $game->slug);
        $this->assertSame(['wuwa', 'wuthering-waves'], $game->aliases);
        $this->assertSame('Wuthering Waves', $game->name);
    }

    public function testListsTheActiveProfilesOfTheUserAccounts(): void
    {
        $user = new User();
        $active = (new KurogamesGameProfile())->setGameUid('600000001')->setActive(true);
        $inactive = (new KurogamesGameProfile())->setGameUid('700000001')->setActive(false);
        $account = (new KurogamesAccount())->setUser($user)->addGameProfile($active)->addGameProfile($inactive);

        $this->assertSame([$active], $this->createProvider([$account])->findProfilesOf($user));
    }

    public function testOnlyARefusedRenewalIsAnAccountProblem(): void
    {
        $provider = $this->createProvider();
        $account = (new KurogamesAccount())->setAccessToken(null)->setTokenExpiresAt(new \DateTimeImmutable('2020-01-01'));

        $this->assertTrue($provider->getAccountHealth($account)->ok);

        $health = $provider->getAccountHealth($account->setTokenRefreshFailed(true));
        $this->assertFalse($health->ok);
        $this->assertNotNull($health->problem);
    }

    public function testContextHasTheRuntimeDataTheNotesSectionsRead(): void
    {
        $provider = $this->createProvider();
        $account = (new KurogamesAccount())->setUser(new User());
        $profile = (new KurogamesGameProfile())->setAccount($account)->setGameBiz(WutheringWavesService::GAME_BIZ)->setGameUid('600000001')->setRegion('Europe');
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($profile, 12);

        // Built without any API call: the stubbed service has no session service nor SDK client
        $context = $provider->createContext($profile, true);

        $this->assertSame('kurogames', $context->ref->provider);
        $this->assertSame(12, $context->ref->id);
        $this->assertSame('ww', $context->game->slug);
        $this->assertInstanceOf(WutheringWavesService::class, $context->gameService);
        $this->assertInstanceOf(HasStaminaInterface::class, $context->gameService);
        $this->assertInstanceOf(HasDailiesInterface::class, $context->gameService);
        $this->assertInstanceOf(HasWeekliesInterface::class, $context->gameService);
        $this->assertInstanceOf(RuntimeAccountData::class, $context->accountData);
        $this->assertSame($profile, $context->accountData->getGameProfile());
        $this->assertSame($account, $context->accountData->getAccount());
        $this->assertSame($account->getUser(), $context->accountData->getUser());
        $this->assertTrue($context->fresh);
    }

    public function testContextNeedsAKnownGameAndASavedProfile(): void
    {
        $provider = $this->createProvider();

        try {
            $provider->createContext((new KurogamesGameProfile())->setGameBiz(WutheringWavesService::GAME_BIZ));
            $this->fail('A profile without id has no context.');
        } catch (\RuntimeException) {
        }

        $unknown = (new KurogamesGameProfile())->setGameBiz('pgr');
        (new \ReflectionProperty(KurogamesGameProfile::class, 'id'))->setValue($unknown, 13);
        $this->expectException(\RuntimeException::class);
        $provider->createContext($unknown);
    }

    public function testSettingsUseTheSharedKeysAndTheProfileFields(): void
    {
        $settings = $this->createProvider()->getSettings();

        $this->assertSame(['code_redeem', 'stamina', 'dailies', 'weeklies', 'pulls_reminder'], array_map(static fn (ProfileSetting $setting): string => $setting->key, $settings));
        $this->assertSame([
            HasCodeNotificationsInterface::class => ['codeRedeem'],
            HasStaminaInterface::class => ['staminaCheck', 'staminaThreshold'],
            HasDailiesInterface::class => ['dailiesCheck'],
            HasWeekliesInterface::class => ['weekliesCheck'],
            GameInterface::class => ['pullsReminder', 'pullsReminderDays'],
        ], ProfileSetting::fieldsByCapability(KurogamesProfileSettings::all()));

        // Every field is a property of the profile entity
        foreach ($settings as $setting) {
            foreach ($setting->getFields() as $field) {
                $this->assertTrue(property_exists(KurogamesGameProfile::class, $field), $field);
            }
        }
    }
}
