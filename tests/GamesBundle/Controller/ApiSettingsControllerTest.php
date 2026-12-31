<?php

namespace App\Tests\GamesBundle\Controller;

use App\GamesBundle\Model\CheckIn\CheckInNotification;
use App\CoreBundle\Entity\User;
use App\GamesBundle\Entity\GamesSettings;
use App\GamesBundle\Repository\GamesSettingsRepository;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The settings of the games site, one row per user, and the default ones of who never saved them.
 */
class ApiSettingsControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string PATH = '/api/settings';

    private ?GamesSettings $saved = null;

    /**
     * @param list<string> $roles
     */
    private function createSettingsClient(array $roles = ['ROLE_USER_GAMES', 'ROLE_USER_HOYOVERSE']): KernelBrowser
    {
        foreach (['ROLE_USER_GAMES', 'ROLE_USER_HOYOVERSE'] as $name) {
            $this->roles[$name] = self::role($name, $name, 'Games');
        }
        $client = $this->createClientWithoutDatabase();
        // The stubs below stay for the second request
        $client->disableReboot();
        $user = $this->createUser($roles)->setTelegramChatId('123')->setDiscordUserId(null);
        $this->logIn($client, $user);

        $settings = $this->createStub(GamesSettingsRepository::class);
        $settings->method('getOrDefault')->willReturnCallback(fn (User $user): GamesSettings => $this->saved ?? new GamesSettings($user));
        $settings->method('save')->willReturnCallback(function (GamesSettings $settings): void {
            $this->saved = $settings;
        });
        static::getContainer()->set(GamesSettingsRepository::class, $settings);

        return $client;
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function put(KernelBrowser $client, array $body): void
    {
        $client->jsonRequest('PUT', self::url('games.domain_name', self::PATH), $body + ['check_in_notification' => 'problems']);
    }

    public function testAUserWhoNeverSavedThemHasEveryPlatform(): void
    {
        $client = $this->createSettingsClient();

        $client->request('GET', self::url('games.domain_name', self::PATH));

        $this->assertResponseIsSuccessful();
        $this->assertSame(['notification_platforms' => ['discord', 'telegram'], 'check_in_notification' => 'always', 'linked' => ['discord' => false, 'telegram' => true]], self::jsonResponse($client));
        $this->assertNull($this->saved);
    }

    public function testAChangeIsSaved(): void
    {
        $client = $this->createSettingsClient();

        self::put($client, ['notification_platforms' => ['telegram']]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['telegram'], self::jsonResponse($client)['notification_platforms']);
        $this->assertSame(['telegram'], $this->saved?->getNotificationPlatforms());
        $this->assertSame(CheckInNotification::Problems, $this->saved?->getCheckInNotification());

        self::put($client, ['notification_platforms' => []]);
        $this->assertResponseIsSuccessful();
        $this->assertSame([], $this->saved?->getNotificationPlatforms());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'unknown platform' => [['notification_platforms' => ['email']]];
        yield 'twice the same' => [['notification_platforms' => ['discord', 'discord']]];
        yield 'an object' => [['notification_platforms' => ['x' => 'discord']]];
        yield 'no platforms' => [[]];
        yield 'unknown choice of the check-ins' => [['notification_platforms' => [], 'check_in_notification' => 'never']];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsRefused(array $body): void
    {
        $client = $this->createSettingsClient();

        self::put($client, $body);

        $this->assertResponseStatusCodeSame(422);
        $this->assertNull($this->saved);
    }

    public function testGamesRoleIsRequired(): void
    {
        $client = $this->createSettingsClient(['ROLE_USER_HOYOVERSE']);

        $client->request('GET', self::url('games.domain_name', self::PATH));

        $this->assertResponseStatusCodeSame(403);
    }
}
