<?php

namespace App\Tests\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\UserRoleResolver;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GamesBundle\Service\Pull\Card\PullCardBuilderRegistry;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\GamesBundle\Service\Pull\Card\Fixtures\FakePullCardBuilder;
use App\Tests\GamesBundle\Status\Fixtures\FakeGameProfile;
use App\Tests\GamesBundle\Status\Fixtures\FakeProfileProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/{provider}/gameProfiles/{id}/pulls/export through the whole HTTP stack, without a database: the real
 * exporter over the rows of a fake provider.
 */
class ApiPullsExportControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string HEADER = '"Time zone",Banner,Pull,Item,Type,Rarity,Pity,Rate-up,Origin,"Pull ID"';

    private FakePullCardBuilder $builder;
    private FakeProfileProvider $provider;

    protected function setUp(): void
    {
        $this->roles['ROLE_USER_GAMES'] = self::role('ROLE_USER_GAMES', 'Games', 'Games');
        $this->roles['ROLE_USER_FAKE'] = self::role('ROLE_USER_FAKE', 'Fake games', 'Games');

        $this->builder = new FakePullCardBuilder(['fake_game']);
        $this->builder->timezone = new \DateTimeZone('+01:00');
        $this->builder->items = [
            'char' => [
                self::item(['pull_number' => 1, 'name' => 'Unknown', 'item_type' => 'unknown', 'rarity' => 0, 'pity' => null, 'origin' => 'filler', 'pull_id' => 'filler_1']),
                self::item(['pull_number' => 2, 'name' => 'Ellen, "the maid"', 'rarity' => 4, 'pity' => 74, 'is_up' => true, 'origin' => 'manual', 'pull_id' => 'manual_1']),
            ],
            'weapon' => [
                self::item(['pull_number' => 1, 'gacha_name' => 'Winter Hunt', 'pool_version' => 2, 'name' => '=HYPERLINK("https://example.test")', 'item_type_label' => 'Weapon', 'rarity' => 3, 'is_up' => false]),
                self::item(['pull_number' => null, 'name' => 'Königin 女王', 'rarity' => 9, 'pity' => null]),
                self::item(['pull_number' => null, 'name' => 'Headhunting Dossier', 'item_id' => null, 'rarity' => null, 'pity' => null, 'bonus_label' => 'Headhunting Dossier', 'seq_id' => '1047', 'pull_id' => null]),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function item(array $fields): array
    {
        return $fields + ['gacha_name' => 'Exclusive Channel', 'item_type' => 'Agent', 'pity' => 1, 'pulled_at' => '2026-12-20 14:03:22', 'origin' => 'recorded', 'is_up' => null, 'pull_id' => '1755065400000012345'];
    }

    /**
     * @param list<string> $roles
     */
    private function createExportClient(array $roles = ['ROLE_USER_GAMES', 'ROLE_USER_FAKE']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $container = static::getContainer();
        $this->provider = new FakeProfileProvider('fake', FakeGameProfile::class);
        $registry = new GameProfileRegistry([$this->provider], $container->get(UserRoleResolver::class), ['fake' => 'ROLE_USER_FAKE']);
        $container->set(GameProfileRegistry::class, $registry);
        $container->set(PullCardBuilderRegistry::class, new PullCardBuilderRegistry([$this->builder], $registry));

        $user = $this->createUser($roles);
        $this->logIn($client, $user);
        $this->provider->profiles = [FakeGameProfile::ownedBy($user, 5), FakeGameProfile::ownedBy($user, 6, 'untracked_game')];

        return $client;
    }

    /**
     * @return list<string> lines of the file, without the BOM
     */
    private static function export(KernelBrowser $client, string $path): array
    {
        $client->request('GET', self::url('games.domain_name', $path));
        self::assertResponseIsSuccessful();
        $csv = $client->getInternalResponse()->getContent();
        self::assertStringStartsWith("\xEF\xBB\xBF".'Date,'.self::HEADER."\n", $csv);

        return explode("\n", rtrim($csv, "\n"));
    }

    public function testEveryBannerGoesInOneFile(): void
    {
        $client = $this->createExportClient();

        $lines = self::export($client, '/api/fake/gameProfiles/5/pulls/export');

        self::assertSame([
            '"2026-12-20 14:03:22",UTC+01:00,"Exclusive Channel",1,Unknown,,,,,filler,',
            '"2026-12-20 14:03:22",UTC+01:00,"Exclusive Channel",2,"Ellen, ""the maid""",Agent,S-Rank,74,yes,manual,',
            '"2026-12-20 14:03:22",UTC+01:00,"Winter Hunt #2",1,"\'=HYPERLINK(""https://example.test"")",Weapon,A-Rank,1,no,recorded,1755065400000012345',
            '"2026-12-20 14:03:22",UTC+01:00,"Exclusive Channel",,"Königin 女王",Agent,9,,,recorded,1755065400000012345',
            '"2026-12-20 14:03:22",UTC+01:00,"Exclusive Channel",,"Headhunting Dossier",,,,,recorded,1047',
        ], \array_slice($lines, 1));

        $response = $client->getResponse();
        self::assertSame('text/csv; charset=utf-8', $response->headers->get('Content-Type'));
        self::assertMatchesRegularExpression('/^attachment; filename=fake-game-8000005-all-banners-\d{4}-\d{2}-\d{2}\.csv$/', (string) $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testOneBannerAlsoWithoutPulls(): void
    {
        $client = $this->createExportClient();

        self::assertCount(4, self::export($client, '/api/fake/gameProfiles/5/pulls/export?banner=weapon'));
        self::assertStringContainsString('filename=fake-game-8000005-weapon-event-', (string) $client->getResponse()->headers->get('Content-Disposition'));

        self::assertCount(1, self::export($client, '/api/fake/gameProfiles/5/pulls/export?banner=200'));
    }

    public function testAnUnknownTimezoneIsLeftEmpty(): void
    {
        $this->builder->timezone = null;

        self::assertStringStartsWith('"2026-12-20 14:03:22",,"Exclusive Channel"', self::export($this->createExportClient(), '/api/fake/gameProfiles/5/pulls/export')[1]);
    }

    public function testUnknownBannersAndGamesWithoutATrackerAreRefused(): void
    {
        $client = $this->createExportClient();

        $client->request('GET', self::url('games.domain_name', '/api/fake/gameProfiles/5/pulls/export?banner=nope'));
        self::assertResponseStatusCodeSame(400);
        self::assertSame('Unknown banner "nope".', self::jsonResponse($client)['detail']);

        $client->request('GET', self::url('games.domain_name', '/api/fake/gameProfiles/6/pulls/export'));
        self::assertResponseStatusCodeSame(400);
    }

    public function testTheProfileOfAnotherUserIsNotFound(): void
    {
        $client = $this->createExportClient();
        $someoneElse = (new User())->setEmail('other@example.test')->setPassword('x');
        (new \ReflectionProperty(User::class, 'id'))->setValue($someoneElse, 7);
        $this->provider->profiles[] = FakeGameProfile::ownedBy($someoneElse, 8, accountId: 2);

        $client->request('GET', self::url('games.domain_name', '/api/fake/gameProfiles/8/pulls/export'));

        self::assertResponseStatusCodeSame(404);
    }
}
