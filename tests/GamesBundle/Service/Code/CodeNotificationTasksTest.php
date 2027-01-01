<?php

namespace App\Tests\GamesBundle\Service\Code;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\GamesBundle\Model\Game\GameProfileInterface;
use App\GamesBundle\Presenter\GameProfileEmbedFactory;
use App\GamesBundle\Service\Code\ManualCodeNotifier;
use App\GamesBundle\Service\Code\RedeemCodeNotifier;
use App\GryphlineBundle\Entity\GryphlineAccount;
use App\GryphlineBundle\Entity\GryphlineGameProfile;
use App\GryphlineBundle\Message\Batch\CodeRedeemBatchMessage as GryphlineCodeRedeemBatchMessage;
use App\GryphlineBundle\MessageHandler\Batch\CodeRedeemBatchHandler as GryphlineCodeRedeemBatchHandler;
use App\GryphlineBundle\Repository\GryphlineGameProfileRepository;
use App\PerfectworldBundle\Entity\PerfectworldAccount;
use App\PerfectworldBundle\Entity\PerfectworldGameProfile;
use App\PerfectworldBundle\Message\Batch\CodeRedeemBatchMessage as PerfectworldCodeRedeemBatchMessage;
use App\PerfectworldBundle\MessageHandler\Batch\CodeRedeemBatchHandler as PerfectworldCodeRedeemBatchHandler;
use App\PerfectworldBundle\Repository\PerfectworldGameProfileRepository;
use App\Tests\GamesBundle\GamesNotifierTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The "code_redeem" task of Arknights: Endfield and Neverness to Everness, with the handlers, the game services and the
 * pools of the container. The rules shared with Wuthering Waves are in CodeRedeemHandlersTest and ManualCodeNotifierTest.
 */
class CodeNotificationTasksTest extends KernelTestCase
{
    use GamesNotifierTestTrait;

    /** @var list<UniversalEmbed> */
    private array $sent = [];

    /** @var list<string> */
    private array $requests = [];

    private function replaceNotifier(string $codes): void
    {
        $client = new MockHttpClient(function (string $method, string $url) use ($codes): MockResponse {
            $this->requests[] = $method . ' ' . $url;

            return new MockResponse($codes);
        }, 'https://api.ennead.cc');
        $notifier = $this->gamesNotifier(function (array $recipients, UniversalEmbed $embed): void {
            $this->sent[] = $embed;
        });

        static::getContainer()->set(RedeemCodeNotifier::class, new RedeemCodeNotifier($client, new ManualCodeNotifier($notifier, new GameProfileEmbedFactory(new MockClock()))));
    }

    private static function withId(GameProfileInterface $profile): GameProfileInterface
    {
        new \ReflectionProperty($profile, 'id')->setValue($profile, 7);

        return $profile;
    }

    public function testEndfieldCodesAreNotifiedOnce(): void
    {
        $profile = self::withId(new GryphlineGameProfile()->setAccount(new GryphlineAccount()->setUser(new User()->setDiscordUserId('u1')))->setGameUid('1234567'));
        $repository = $this->createMock(GryphlineGameProfileRepository::class);
        $repository->expects($this->exactly(2))->method('findEligibleProfiles')->with('codeRedeem', 'endfield')->willReturn([$profile]);
        static::getContainer()->set(GryphlineGameProfileRepository::class, $repository);
        // From the answer of 2027-01-01
        $this->replaceNotifier('[{"code":"ENDFIELDV2","rewards":["Sticker: 1st Anniversary Transparent Card x1","T-Creds x107000"]}]');
        static::getContainer()->get('gryphline.code_notifications.cache')->clear();

        $handler = static::getContainer()->get(GryphlineCodeRedeemBatchHandler::class);
        $handler(new GryphlineCodeRedeemBatchMessage());
        $handler(new GryphlineCodeRedeemBatchMessage());

        self::assertSame(array_fill(0, 2, 'GET https://api.ennead.cc/codes/endfield'), $this->requests);
        self::assertCount(1, $this->sent);
        self::assertSame('Arknights: Endfield - Code Redeem', $this->sent[0]->getTitle());
        self::assertStringContainsString('Settings → Platform & Account → Exchange Code', (string) $this->sent[0]->getDescription());
        self::assertSame("`ENDFIELDV2`\nSticker: 1st Anniversary Transparent Card x1\nT-Creds x107000", $this->sent[0]->getFields()[0]->getValue());
    }

    public function testNteCodesAreNotifiedOnce(): void
    {
        $profile = self::withId(new PerfectworldGameProfile()->setAccount(new PerfectworldAccount()->setUser(new User()->setDiscordUserId('u1')))->setGameName('Neverness to Everness')->setGameUid('1234567'));
        $repository = $this->createMock(PerfectworldGameProfileRepository::class);
        $repository->expects($this->exactly(2))->method('findBy')->with(['active' => true, 'codeRedeem' => true, 'gameBiz' => 'nte'])->willReturn([$profile]);
        static::getContainer()->set(PerfectworldGameProfileRepository::class, $repository);
        // The answer of 2027-01-01
        $this->replaceNotifier('[{"code":"WINTERGIFTNTE","rewards":["Annulith x30","Fons x50000","Senior Hunter Guide x3"]}]');
        static::getContainer()->get('perfectworld.code_notifications.cache')->clear();

        $handler = static::getContainer()->get(PerfectworldCodeRedeemBatchHandler::class);
        $handler(new PerfectworldCodeRedeemBatchMessage());
        $handler(new PerfectworldCodeRedeemBatchMessage());

        self::assertSame(array_fill(0, 2, 'GET https://api.ennead.cc/codes/nte'), $this->requests);
        self::assertCount(1, $this->sent);
        self::assertSame('Neverness to Everness - Code Redeem', $this->sent[0]->getTitle());
        self::assertStringContainsString('Redeem Code', (string) $this->sent[0]->getDescription());
        self::assertSame("`WINTERGIFTNTE`\nAnnulith x30\nFons x50000\nSenior Hunter Guide x3", $this->sent[0]->getFields()[0]->getValue());
    }

    /**
     * @return iterable<string, array{string, string, class-string}>
     */
    public static function providers(): iterable
    {
        yield 'Gryphline' => ['gryphline', GryphlineCodeRedeemBatchHandler::class, GryphlineCodeRedeemBatchMessage::class];
        yield 'Perfect World' => ['perfectworld', PerfectworldCodeRedeemBatchHandler::class, PerfectworldCodeRedeemBatchMessage::class];
    }

    /**
     * @param class-string $handler
     * @param class-string $message
     */
    #[DataProvider('providers')]
    public function testTheTaskIsScheduledAndRemembersTheCodesForever(string $provider, string $handler, string $message): void
    {
        $task = static::getContainer()->getParameter($provider . '.tasks')['code_redeem'];
        self::assertTrue($task['enabled']);
        self::assertSame($message, $task['message_class']);
        self::assertSame('*/15 * * * *', $task['cron']);

        $pool = static::getContainer()->get($provider . '.code_notifications.cache');
        self::assertSame($pool, new \ReflectionProperty($handler, 'cache')->getValue(static::getContainer()->get($handler)));
        // A code can stay active for years: an expiry would notify it again
        $adapter = $pool instanceof TraceableAdapter ? $pool->getPool() : $pool;
        self::assertSame(0, new \ReflectionProperty(AbstractAdapter::class, 'defaultLifetime')->getValue($adapter));
    }
}
