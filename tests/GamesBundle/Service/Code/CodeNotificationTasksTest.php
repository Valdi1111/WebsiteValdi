<?php

namespace App\Tests\GamesBundle\Service\Code;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Model\Code\RedeemedCodeRepositoryInterface;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Repository\GameCodeRepository;
use App\GamesBundle\Service\Code\GameCodes;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GamesBundle\Service\Code\RedeemedCodes;
use App\GamesBundle\Service\Profile\GameProfileRegistry;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Message\Batch\CodeRedeemBatchMessage as GryphlineCodeRedeemBatchMessage;
use App\GryphlineBundle\Repository\GryphlineRedeemedCodeRepository;
use App\HoyoverseBundle\Entity\HoyoverseGameProfile;
use App\HoyoverseBundle\Repository\HoyoverseRedeemedCodeRepository;
use App\KurogamesBundle\Entity\KurogamesGameProfile;
use App\KurogamesBundle\Repository\KurogamesRedeemedCodeRepository;
use App\PerfectworldBundle\Entity\PerfectworldAccount;
use App\PerfectworldBundle\Entity\PerfectworldGameProfile;
use App\PerfectworldBundle\Message\Batch\CodeRedeemBatchMessage as PerfectworldCodeRedeemBatchMessage;
use App\PerfectworldBundle\MessageHandler\Batch\CodeRedeemBatchHandler as PerfectworldCodeRedeemBatchHandler;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use App\PerfectworldBundle\Repository\PerfectworldRedeemedCodeRepository;
use App\Tests\GamesBundle\Fixtures\InMemoryGameCodeRepository;
use App\Tests\GamesBundle\GamesNotifierTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The "code_redeem" task of Neverness to Everness with the handler, the game service and the slug of the container, the
 * schedule of Gryphline (its task is in CodeRedeemHandlersTest of GryphlineBundle), and the table of each provider. The
 * rules shared with Wuthering Waves are in CodeRedeemHandlersTest of KurogamesBundle and in ManualCodeNotifierTest.
 */
class CodeNotificationTasksTest extends KernelTestCase
{
    use GamesNotifierTestTrait;

    /** @var list<UniversalEmbed> */
    private array $sent = [];

    /** @var list<string> */
    private array $requests = [];

    private InMemoryGameCodeRepository $gameCodes;

    private function replaceNotifier(string $codes): void
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($codes): MockResponse {
            $this->requests[] = $method . ' ' . $url;

            return new MockResponse($codes);
        }, 'https://api.ennead.cc');
        $notifier = $this->gamesNotifier(function (array $recipients, UniversalEmbed $embed): void {
            $this->sent[] = $embed;
        });

        $container = static::getContainer();
        $container->set(GameCodeRepository::class, $this->gameCodes = new InMemoryGameCodeRepository());
        $gameCodes = $container->get(GameCodes::class);
        $container->set(RedeemCodeNotifier::class, new RedeemCodeNotifier(
            $client,
            $gameCodes,
            new ManualCodeNotifier($notifier, new GameProfileEmbedFactory(new MockClock()), $gameCodes, $container->get(RedeemedCodes::class)),
            $container->get(GameProfileRegistry::class),
        ));
    }

    private static function withId(GameProfileInterface $profile): GameProfileInterface
    {
        new \ReflectionProperty($profile, 'id')->setValue($profile, 7);

        return $profile;
    }

    public function testNteCodesAreNotifiedOnce(): void
    {
        $profile = self::withId(new PerfectworldGameProfile()->setAccount(new PerfectworldAccount()->setUser(new User()->setDiscordUserId('u1')))->setGameBiz('nte')->setGameName('Neverness to Everness')->setGameUid('1234567'));
        $repository = $this->createMock(PerfectworldGameProfileRepository::class);
        $repository->expects($this->exactly(2))->method('findEligibleProfiles')->with('codeRedeem', 'nte')->willReturn([$profile]);
        static::getContainer()->set(PerfectworldGameProfileRepository::class, $repository);
        // The answer of 2027-01-01
        $this->replaceNotifier('[{"code":"WINTERGIFTNTE","rewards":["Annulith x30","Fons x50000","Senior Hunter Guide x3"]}]');

        $handler = static::getContainer()->get(PerfectworldCodeRedeemBatchHandler::class);
        $handler(new PerfectworldCodeRedeemBatchMessage());
        $handler(new PerfectworldCodeRedeemBatchMessage());

        self::assertSame(array_fill(0, 2, 'GET https://api.ennead.cc/codes/nte'), $this->requests);
        self::assertCount(1, $this->sent);
        self::assertSame('Neverness to Everness - Code Redeem', $this->sent[0]->getTitle());
        self::assertStringContainsString('Redeem Code', (string) $this->sent[0]->getDescription());
        self::assertSame("`WINTERGIFTNTE`\nAnnulith x30\nFons x50000\nSenior Hunter Guide x3", $this->sent[0]->getFields()[0]->getValue());

        self::assertSame(['WINTERGIFTNTE'], $this->gameCodes->announced());
        self::assertSame($this->gameCodes->codes, $this->gameCodes->findActive('nte'));
    }

    /**
     * @return iterable<string, array{string, class-string}>
     */
    public static function providers(): iterable
    {
        yield 'Gryphline' => ['gryphline', GryphlineCodeRedeemBatchMessage::class];
        yield 'Perfect World' => ['perfectworld', PerfectworldCodeRedeemBatchMessage::class];
    }

    /**
     * @param class-string $message
     */
    #[DataProvider('providers')]
    public function testTheTaskIsScheduled(string $provider, string $message): void
    {
        $task = static::getContainer()->getParameter($provider . '.tasks')['code_redeem'];
        self::assertTrue($task['enabled']);
        self::assertSame($message, $task['message_class']);
        self::assertSame('*/15 * * * *', $task['cron']);
    }

    /**
     * @return iterable<string, array{GameProfileInterface, class-string}>
     */
    public static function tables(): iterable
    {
        yield 'HoYoverse' => [new HoyoverseGameProfile(), HoyoverseRedeemedCodeRepository::class];
        yield 'Gryphline' => [new GryphlineGameProfile(), GryphlineRedeemedCodeRepository::class];
        yield 'Kuro Games' => [new KurogamesGameProfile(), KurogamesRedeemedCodeRepository::class];
        yield 'Perfect World' => [new PerfectworldGameProfile(), PerfectworldRedeemedCodeRepository::class];
    }

    /**
     * The database keeps the codes forever: a code can stay active for years, and it must not be sent or notified again.
     *
     * @param class-string $expected
     */
    #[DataProvider('tables')]
    public function testTheCodesOfAProfileAreInTheTableOfItsProvider(GameProfileInterface $profile, string $expected): void
    {
        $repositories = new \ReflectionProperty(RedeemedCodes::class, 'repositories')->getValue(static::getContainer()->get(RedeemedCodes::class));
        $supporting = array_values(array_filter([...$repositories], static fn (RedeemedCodeRepositoryInterface $repository): bool => $repository->supports($profile)));

        self::assertSame([$expected], array_map(get_class(...), $supporting));
        $code = $supporting[0]->create($profile, 'WINTERGIFTNTE');
        self::assertInstanceOf($supporting[0]->getClassName(), $code);
        self::assertSame($profile, $code->getGameProfile());
    }
}
