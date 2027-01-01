<?php

namespace App\Tests\GamesBundle\Controller;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\UserRoleResolver;
use App\GamesBundle\Model\Code\CodeOutcome;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Model\Game\HasCodeRedemptionInterface;
use App\GamesBundle\Repository\GameCodeRepository;
use App\GamesBundle\Service\Code\GameCodes;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use App\Tests\GamesBundle\Fixtures\FakeCodeGame;
use App\Tests\GamesBundle\Fixtures\InMemoryGameCodeRepository;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use App\Tests\GamesBundle\Status\Fixtures\FakeGameProfile;
use App\Tests\GamesBundle\Status\Fixtures\FakeProfileProvider;
use App\Tests\GamesBundle\Status\Fixtures\OtherFakeGameProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * /api/{provider}/gameProfiles/{id}/codes through the whole HTTP stack, without a database. The registry holds two fake
 * providers behind the real role resolver. Which codes are in each list is in ProfileCodeListTest.
 */
class ApiProfileCodesControllerTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string PATH = '/api/fake/gameProfiles/5/codes';

    private FakeProfileProvider $fake;
    private FakeProfileProvider $other;
    private InMemoryRedeemedCodeRepository $redeemedCodes;
    private RedeemedCodes $memory;
    private User $user;

    protected function setUp(): void
    {
        $this->roles['ROLE_USER_GAMES'] = self::role('ROLE_USER_GAMES', 'Games', 'Games');
        $this->roles['ROLE_USER_FAKE'] = self::role('ROLE_USER_FAKE', 'Fake games', 'Games');
        $this->roles['ROLE_USER_OTHER'] = self::role('ROLE_USER_OTHER', 'Other games', 'Games');

        $this->fake = new FakeProfileProvider('fake', FakeGameProfile::class);
        $this->fake->services = ['fake_game' => new FakeCodeGame(), 'without_codes' => new \stdClass()];
        $this->other = new FakeProfileProvider('other', OtherFakeGameProfile::class);
        $this->other->services = ['fake_game' => new FakeCodeGame()];
    }

    /**
     * The source lists ACTIVE and SECOND, and does not list GONE any more.
     *
     * @param list<string> $roles roles of the logged-in user
     */
    private function createCodesClient(array $roles = ['ROLE_USER_GAMES', 'ROLE_USER_FAKE']): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $container = static::getContainer();
        $container->set(GameProfileRegistry::class, new GameProfileRegistry(
            [$this->fake, $this->other],
            $container->get(UserRoleResolver::class),
            ['fake' => 'ROLE_USER_FAKE', 'other' => 'ROLE_USER_OTHER'],
        ));

        $gameCodes = new InMemoryGameCodeRepository();
        foreach ([['GONE'], ['ACTIVE', 'SECOND']] as $codes) {
            new GameCodes($gameCodes, new MockClock())->update('fg', array_map(static fn (string $code): RedeemCode => new RedeemCode($code, ['Crystal x30']), $codes));
        }
        $container->set(GameCodeRepository::class, $gameCodes);
        $this->redeemedCodes = new InMemoryRedeemedCodeRepository();
        $container->set(RedeemedCodes::class, $this->memory = new RedeemedCodes([$this->redeemedCodes], new MockClock()));

        $this->user = $this->createUser($roles);
        $this->logIn($client, $this->user);
        $this->fake->profiles = [FakeGameProfile::ownedBy($this->user, 5), FakeGameProfile::ownedBy($this->user, 8, 'without_codes')];

        return $client;
    }

    /**
     * @return array<mixed>
     */
    private static function request(KernelBrowser $client, string $method, string $path): array
    {
        $client->request($method, self::url('games.domain_name', $path));

        return self::jsonResponse($client);
    }

    public function testTheListOfTheProfile(): void
    {
        $client = $this->createCodesClient();

        $json = self::request($client, 'GET', self::PATH);

        $this->assertResponseIsSuccessful();
        $this->assertSame(['instructions', 'to_redeem', 'older', 'history'], array_keys($json));
        $this->assertSame(FakeCodeGame::INSTRUCTIONS, $json['instructions']);
        $this->assertSame(['ACTIVE', 'SECOND'], array_column($json['to_redeem'], 'code'));
        $this->assertSame(['code', 'rewards', 'seen_at'], array_keys($json['to_redeem'][0]));
        $this->assertSame(['Crystal x30'], $json['to_redeem'][0]['rewards']);
        $this->assertSame([], $json['older']);
        $this->assertSame([], $json['history']);
    }

    public function testACodeIsMarkedAsRedeemedThenTheMarkIsUndone(): void
    {
        $client = $this->createCodesClient();

        $json = self::request($client, 'PUT', self::PATH . '/ACTIVE/confirmation');

        $this->assertResponseIsSuccessful();
        $this->assertSame(['SECOND'], array_column($json['to_redeem'], 'code'));
        $this->assertSame([['ACTIVE', 'confirmed', null, true]], array_map(static fn (array $code): array => [$code['code'], $code['outcome'], $code['answer_code'], $code['can_undo']], $json['history']));
        $this->assertSame(['ACTIVE' => null], $this->redeemedCodes->outcomes(5));
        // The answer is the list of the page
        $this->assertSame($json, self::request($client, 'GET', self::PATH));

        $json = self::request($client, 'DELETE', self::PATH . '/ACTIVE/confirmation');

        $this->assertResponseIsSuccessful();
        $this->assertSame(['ACTIVE', 'SECOND'], array_column($json['to_redeem'], 'code'));
        $this->assertSame([], $json['history']);
        $this->assertSame([], $this->redeemedCodes->codes[5]);
    }

    public function testACodeThatTheSiteLeftToThePlayer(): void
    {
        $this->fake->services['fake_game'] = new class extends FakeCodeGame implements HasCodeRedemptionInterface {
        };
        $client = $this->createCodesClient();
        $this->memory->record($this->fake->profiles[0], new RedeemCode('ACTIVE'), CodeOutcome::ByHand, 12003);
        $this->memory->record($this->fake->profiles[0], new RedeemCode('SECOND'), CodeOutcome::AlreadyUsed, 11005);

        $json = self::request($client, 'GET', self::PATH);
        $this->assertNull($json['instructions']);
        $this->assertSame(['ACTIVE'], array_column($json['to_redeem'], 'code'));
        $this->assertSame([['SECOND', 'already_used', 11005, false]], array_map(static fn (array $code): array => [$code['code'], $code['outcome'], $code['answer_code'], $code['can_undo']], $json['history']));

        self::request($client, 'PUT', self::PATH . '/ACTIVE/confirmation');
        $json = self::request($client, 'DELETE', self::PATH . '/ACTIVE/confirmation');
        $this->assertSame(['ACTIVE'], array_column($json['to_redeem'], 'code'));
        $this->assertSame(['ACTIVE' => 'by_hand', 'SECOND' => 'already_used'], $this->redeemedCodes->outcomes(5));
    }

    public function testACodeThatIsNotActiveCannotBeMarked(): void
    {
        $client = $this->createCodesClient();

        foreach (['GONE', 'UNKNOWN'] as $code) {
            $json = self::request($client, 'PUT', self::PATH . '/' . $code . '/confirmation');
            $this->assertResponseStatusCodeSame(404);
            $this->assertSame('This code is not active any more.', $json['detail']);
        }
        $this->assertSame([], $this->redeemedCodes->codes);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function actions(): iterable
    {
        yield 'list' => ['GET', ''];
        yield 'confirm' => ['PUT', '/ACTIVE/confirmation'];
        yield 'undo' => ['DELETE', '/ACTIVE/confirmation'];
    }

    #[DataProvider('actions')]
    public function testAProfileOfAnotherUserIsNotFound(string $method, string $path): void
    {
        $client = $this->createCodesClient();
        $someoneElse = (new User())->setEmail('other@example.test')->setPassword('x');
        (new \ReflectionProperty(User::class, 'id'))->setValue($someoneElse, 7);
        $this->fake->profiles[] = $theirs = FakeGameProfile::ownedBy($someoneElse, 6, accountId: 2);
        $this->memory->confirm($theirs, new RedeemCode('ACTIVE'));

        self::request($client, $method, '/api/fake/gameProfiles/6/codes' . $path);

        $this->assertResponseStatusCodeSame(404);
        $this->assertCount(1, $this->redeemedCodes->codes[6], 'The mark of the other user is still there');
    }

    #[DataProvider('actions')]
    public function testAGameWithoutCodesIsNotFound(string $method, string $path): void
    {
        $client = $this->createCodesClient();

        self::request($client, $method, '/api/fake/gameProfiles/8/codes' . $path);

        $this->assertResponseStatusCodeSame(404);
        $this->assertSame([], $this->redeemedCodes->codes);
    }

    #[DataProvider('actions')]
    public function testAProviderWithoutRoleOrUnknownIsNotFound(string $method, string $path): void
    {
        $client = $this->createCodesClient();
        $this->other->profiles = [new OtherFakeGameProfile(FakeGameProfile::ownedBy($this->user, 5))];

        foreach (['/api/other/gameProfiles/5/codes', '/api/nope/gameProfiles/5/codes', '/api/fake/gameProfiles/404/codes'] as $codes) {
            self::request($client, $method, $codes . $path);
            $this->assertResponseStatusCodeSame(404, $codes);
        }
        $this->assertSame([], $this->redeemedCodes->codes);
    }

    #[DataProvider('actions')]
    public function testGamesRoleIsRequired(string $method, string $path): void
    {
        $client = $this->createCodesClient(['ROLE_USER_FAKE']);

        self::request($client, $method, self::PATH . $path);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame([], $this->redeemedCodes->codes);
    }
}
