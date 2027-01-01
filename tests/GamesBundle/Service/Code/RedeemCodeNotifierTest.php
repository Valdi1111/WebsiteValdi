<?php

namespace App\Tests\GamesBundle\Service\Code;

use App\CoreBundle\Service\UserRoleResolver;
use App\GamesBundle\Entity\GameCode;
use App\GamesBundle\Exception\RedeemCodesException;
use App\GamesBundle\Model\Code\RedeemCode;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\GameCodes;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\Tests\GamesBundle\Fixtures\FakeCodeGame;
use App\Tests\GamesBundle\Fixtures\InMemoryGameCodeRepository;
use App\Tests\GamesBundle\Fixtures\InMemoryRedeemedCodeRepository;
use App\Tests\GamesBundle\GamesNotifierTestTrait;
use App\Tests\GamesBundle\Status\Fixtures\FakeGameProfile;
use App\Tests\GamesBundle\Status\Fixtures\FakeProfileProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The answers of the source of the codes. The rules of the "code_redeem" task are in CodeRedeemHandlersTest of
 * KurogamesBundle.
 */
class RedeemCodeNotifierTest extends TestCase
{
    use GamesNotifierTestTrait;

    private InMemoryGameCodeRepository $repository;

    private FakeProfileProvider $provider;

    protected function setUp(): void
    {
        $this->repository = new InMemoryGameCodeRepository();
        $this->provider = new FakeProfileProvider();
        $this->provider->services = ['fake_game' => new FakeCodeGame()];
    }

    /**
     * @param array<mixed> $answer
     */
    private function createNotifier(array $answer): RedeemCodeNotifier
    {
        $clock = new MockClock('2027-01-01 12:00:00', 'UTC');
        $gameCodes = new GameCodes($this->repository, $clock);

        return new RedeemCodeNotifier(
            new MockHttpClient(function (string $method, string $url) use ($answer): MockResponse {
                $this->assertSame('GET https://api.ennead.cc/codes/fake', $method . ' ' . $url);

                return new MockResponse(json_encode($answer, \JSON_THROW_ON_ERROR));
            }, 'https://api.ennead.cc'),
            $gameCodes,
            new ManualCodeNotifier($this->gamesNotifier(static function (): void {
            }), new GameProfileEmbedFactory($clock), $gameCodes, new RedeemedCodes([new InMemoryRedeemedCodeRepository()], $clock)),
            new GameProfileRegistry([$this->provider], $this->createStub(UserRoleResolver::class), ['fake' => 'ROLE_FAKE']),
        );
    }

    /**
     * @param array<mixed> $answer
     *
     * @return array<string, list<string>> rewards by code
     */
    private function fetch(array $answer): array
    {
        return array_column(array_map(static fn (RedeemCode $code): array => [$code->code, $code->rewards], $this->createNotifier($answer)->fetchCodes(new FakeCodeGame())), 1, 0);
    }

    public function testBothFormatsOfTheSource(): void
    {
        $active = [['code' => 'GENSHINGIFT', 'rewards' => ['Primogem x50', "Hero's Wit x3"]], ['code' => 'NOREWARDS']];
        $expected = ['GENSHINGIFT' => ['Primogem x50', "Hero's Wit x3"], 'NOREWARDS' => []];

        $this->assertSame($expected, $this->fetch($active));
        $this->assertSame($expected, $this->fetch(['active' => $active, 'inactive' => [['code' => 'EXPIRED', 'rewards' => []]]]));
    }

    public function testNoActiveCode(): void
    {
        $this->assertSame([], $this->fetch([]));
        $this->assertSame([], $this->fetch(['active' => [], 'inactive' => [['code' => 'EXPIRED', 'rewards' => []]]]));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function malformedAnswers(): iterable
    {
        yield 'an error' => [['status' => 'Not Found', 'error' => 'unknown game']];
        yield 'no list in "active"' => [['active' => 'oops']];
        yield 'an object in "active"' => [['active' => ['code' => 'A']]];
    }

    /**
     * @param array<mixed> $answer
     */
    #[DataProvider('malformedAnswers')]
    public function testAnAnswerWithoutAListIsAnError(array $answer): void
    {
        $this->expectException(RedeemCodesException::class);
        $this->expectExceptionMessage('malformed data');

        $this->fetch($answer);
    }

    public function testACodeKeepsItsCaseAndIsListedOnce(): void
    {
        $this->assertSame(
            ['anastasya' => ['Polychrome x60'], '12345678' => []],
            $this->fetch([['code' => 'Anastasya', 'rewards' => ['Polychrome x30']], ['code' => ' anastasya ', 'rewards' => ['Polychrome x60']], ['code' => '12345678']]),
        );
    }

    public function testTheStarRailRewardsKnownByTheirIconHaveAName(): void
    {
        $this->assertSame(['A' => ['Stellar Jade x100', 'Refined Aether x4', "Traveler's Guide x5", 'Credit x50000']], $this->fetch([['code' => 'A', 'rewards' => [
            'Unknown reward (77cb5426637574ba524ac458fa963da0_6409817950389238658) x100',
            'Unknown reward (7cb0e487e051f177d3f41de8d4bbc521_2556290033227986328) x4',
            'Unknown reward (508229a94e4fa459651f64c1cd02687a_6307505132287490837) x5',
            'Unknown reward (0b12bdf76fa4abc6b4d1fdfc0fb4d6f5_4521150989210768295) x50000',
        ]]]));
    }

    public function testAnotherIconIsAnUnknownReward(): void
    {
        $this->assertSame(['A' => ['Unknown reward x4', 'Unknown reward', 'Gift (limited) x1']], $this->fetch([['code' => 'A', 'rewards' => [
            'Unknown reward (00000000000000000000000000000000_1) x4',
            'Unknown reward (00000000000000000000000000000000_2)',
            'Gift (limited) x1',
        ]]]));
    }

    public function testRowsThatAreNotACodeAreSkipped(): void
    {
        $longest = str_repeat('A', 64);

        $this->assertSame([$longest => ['Crystal x30']], $this->fetch([
            ['code' => $longest . 'A', 'rewards' => []],
            ['code' => $longest, 'rewards' => ['Crystal x30', '', '  ', 5, null]],
            ['code' => ' '],
            ['code' => 42],
            ['rewards' => ['Crystal x30']],
            'junk',
        ]));
    }

    public function testReadCodesSavesThemForTheGameOfTheProfile(): void
    {
        $codes = $this->createNotifier([['code' => 'a', 'rewards' => ['Crystal x30']]])->readCodes(new FakeCodeGame(), new FakeGameProfile());

        $this->assertSame($codes, $this->repository->findActive('fg'));
        $this->assertSame('a', $codes[0]->getCode());
        $this->assertSame(['Crystal x30'], $codes[0]->getRewards());
        $this->assertFalse($codes[0]->isAnnounced());
    }

    public function testAPublisherThatAcceptsAnyCaseGetsItsCodesInCapitals(): void
    {
        $codes = $this->createNotifier([['code' => 'Anastasya']])->readCodes(new FakeCodeGame(), new FakeGameProfile(), inCapitals: true);

        $this->assertSame(['ANASTASYA'], array_map(static fn (GameCode $code): string => $code->getCode(), $codes));
    }

    public function testAnErrorOfTheDatabaseDoesNotStopTheOtherGames(): void
    {
        $notifier = $this->createNotifier([['code' => 'A']]);
        $this->repository->failures = 1;
        $logger = new BufferingLogger();

        $notifier->notifyGames(['one' => new FakeCodeGame(), 'two' => new FakeCodeGame()], static fn (): array => [new FakeGameProfile()], $logger);

        $this->assertSame(['error', 'info'], array_column($logger->cleanLogs(), 0));
        $this->assertCount(1, $this->repository->codes);
    }

    public function testAGameWithoutASlugIsNotRead(): void
    {
        $this->provider->services = [];

        try {
            $this->createNotifier([['code' => 'A']])->readCodes(new FakeCodeGame(), new FakeGameProfile());
            $this->fail('The codes cannot be saved without the slug of the game.');
        } catch (RedeemCodesException) {
        }
        $this->assertSame([], $this->repository->codes);
    }
}
