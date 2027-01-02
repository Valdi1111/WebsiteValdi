<?php

namespace App\Tests\AnimeBundle\Controller;

use App\AnimeBundle\Entity\SavedAnimeSettings;
use App\AnimeBundle\Repository\SavedAnimeSettingsRepository;
use App\AnimeBundle\Service\AnimeSettings;
use App\AnimeBundle\Service\Tracker\ListRefreshProgress;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;

/**
 * GET and PUT /api/settings: the Settings page of the anime admins.
 */
class ApiSettingsControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const array DEFAULTS = [
        'main_tracker' => 'myanimelist',
        'main_provider' => 'animeworld',
        'tracker_users' => ['myanimelist' => null, 'anilist' => null],
        'download_statuses' => ['myanimelist' => ['watching', 'plan_to_watch'], 'anilist' => ['watching', 'plan_to_watch']],
    ];

    private SavedAnimeSettings $saved;
    private ListRefreshProgress $refreshes;

    public function testShowsTheChoicesAndTheConfiguration(): void
    {
        $client = $this->client();

        $client->request('GET', self::url('anime.domain_name', '/api/settings'));

        self::assertResponseIsSuccessful();
        ['settings' => $settings, 'configuration' => $configuration] = self::jsonResponse($client);
        self::assertSame(self::DEFAULTS, $settings);
        self::assertSame('env-mal', $configuration['trackers']['myanimelist']['default_user']);
        self::assertNull($configuration['trackers']['anilist']['default_user']);
        self::assertSame(['animeworld', 'animeunity'], array_keys($configuration['providers']));
        self::assertStringStartsWith('https://', $configuration['providers']['animeworld']['url']);
        self::assertSame(['series', 'temp', 'films'], array_keys($configuration['folders']));
        self::assertSame(['download_delays' => [300, 900, 2700], 'link_delay' => 3600, 'link_retries' => 24], $configuration['retries']);
        self::assertContains(['anime:check-new-episodes', '*/5 * * * *'], array_map(static fn(array $task): array => [$task['task'], $task['trigger']], $configuration['schedule']));
        self::assertSame([], array_filter($configuration['schedule'], static fn(array $task): bool => !str_starts_with($task['task'], 'anime:')));
    }

    public function testASecretOnlySaysWhetherItIsSet(): void
    {
        // .env, the only file the tests read, has both empty
        $previous = $_ENV['MAL_CLIENT_ID'];
        $_SERVER['MAL_CLIENT_ID'] = $_ENV['MAL_CLIENT_ID'] = 'a-secret-value';
        try {
            $client = $this->client();
            $client->request('GET', self::url('anime.domain_name', '/api/settings'));
        } finally {
            $_SERVER['MAL_CLIENT_ID'] = $_ENV['MAL_CLIENT_ID'] = $previous;
        }

        self::assertStringNotContainsString('a-secret-value', (string) $client->getResponse()->getContent());
        $configuration = self::jsonResponse($client)['configuration'];
        self::assertTrue($configuration['trackers']['myanimelist']['client_id']);
        self::assertFalse($configuration['providers']['animeworld']['api_key']);
    }

    public function testSavesEveryChoiceAndRefreshesTheListsThatChanged(): void
    {
        $client = $this->client();

        $this->save($client, [
            'main_tracker' => 'anilist',
            'main_provider' => 'animeunity',
            'tracker_users' => ['myanimelist' => ' ', 'anilist' => ' me '],
            'download_statuses' => ['myanimelist' => [], 'anilist' => ['watching', 'on_hold']],
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame(['anilist' => 'me'], $this->saved->getTrackerUsers());
        self::assertSame([
            'settings' => [
                'main_tracker' => 'anilist',
                'main_provider' => 'animeunity',
                'tracker_users' => ['myanimelist' => null, 'anilist' => 'me'],
                'download_statuses' => ['myanimelist' => [], 'anilist' => ['watching', 'on_hold']],
            ],
            'refreshed' => ['anilist'],
        ], self::jsonResponse($client));
        self::assertSame(['anime:cache-refresh --tracker anilist'], self::queuedCommands());
    }

    public function testWhileTheListsAreRefreshedOnlyAnotherUserNameNeedsAnotherRefresh(): void
    {
        $client = $this->client();
        $this->refreshes->of('myanimelist')->start();
        $this->refreshes->of('anilist')->start();

        $this->save($client, ['main_tracker' => 'anilist', 'tracker_users' => ['myanimelist' => null, 'anilist' => 'me']]);
        self::assertSame(['anime:cache-refresh --tracker anilist'], self::queuedCommands());

        $this->save($client, ['tracker_users' => ['myanimelist' => null, 'anilist' => 'me']]);
        self::assertSame(['myanimelist'], self::jsonResponse($client)['refreshed']);
        self::assertSame([], self::queuedCommands(), 'The main tracker changed: its list is being read');
    }

    public function testChoicesThatKeepTheListsRefreshNothing(): void
    {
        $client = $this->client();

        $this->save($client, ['download_statuses' => ['myanimelist' => ['watching'], 'anilist' => ['watching']]]);

        self::assertResponseIsSuccessful();
        self::assertSame([], self::jsonResponse($client)['refreshed']);
        self::assertSame([], self::queuedCommands());
    }

    public function testTheMainTrackerNeedsAUserName(): void
    {
        $client = $this->client();

        $this->save($client, ['main_tracker' => 'anilist']);

        self::assertResponseStatusCodeSame(400);
        self::assertSame('The main tracker needs a user name.', self::jsonResponse($client)['detail']);
        self::assertSame('myanimelist', $this->saved->getMainTracker());
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function invalidProvider(): iterable
    {
        yield 'unknown tracker' => [['main_tracker' => 'kitsu']];
        yield 'unknown provider' => [['main_provider' => 'crunchyroll']];
        yield 'unknown status' => [['download_statuses' => ['myanimelist' => ['reading'], 'anilist' => []]]];
        yield 'a tracker without statuses' => [['download_statuses' => ['myanimelist' => ['watching']]]];
        yield 'statuses that are no list' => [['download_statuses' => ['myanimelist' => 'watching', 'anilist' => []]]];
        yield 'user name that is no text' => [['tracker_users' => ['myanimelist' => ['x'], 'anilist' => null]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('invalidProvider')]
    public function testInvalidChoicesAreRefused(array $body): void
    {
        $client = $this->client();

        $this->save($client, $body);

        self::assertResponseStatusCodeSame(422);
    }

    public function testOnlyAdmins(): void
    {
        $client = $this->client(['ROLE_USER_ANIME']);

        $client->request('GET', self::url('anime.domain_name', '/api/settings'));
        self::assertResponseStatusCodeSame(403);

        $this->save($client, []);
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @param list<string> $roles
     */
    private function client(array $roles = ['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->get('core.scheduled_runs.cache')->clear();
        $this->saved = new SavedAnimeSettings();
        $repository = $this->createStub(SavedAnimeSettingsRepository::class);
        $repository->method('get')->willReturn($this->saved);
        static::getContainer()->set(SavedAnimeSettingsRepository::class, $repository);
        static::getContainer()->set(AnimeSettings::class, new AnimeSettings('env-mal', '', $repository));
        $this->refreshes = new ListRefreshProgress(new ArrayAdapter());
        static::getContainer()->set(ListRefreshProgress::class, $this->refreshes);
        $this->logIn($client, $this->createUser($roles));

        return $client;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function save(KernelBrowser $client, array $changes): void
    {
        $client->request('PUT', self::url('anime.domain_name', '/api/settings'), server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode([...self::DEFAULTS, ...$changes]));
    }

    /**
     * @return list<string>
     */
    private static function queuedCommands(): array
    {
        return array_map(static function (Envelope $envelope): string {
            $message = $envelope->getMessage();
            \assert($message instanceof RunCommandMessage);

            return $message->input;
        }, array_values([...static::getContainer()->get('messenger.transport.operations_async')->getSent()]));
    }
}
