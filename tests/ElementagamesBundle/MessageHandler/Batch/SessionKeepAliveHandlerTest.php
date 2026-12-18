<?php

namespace App\Tests\ElementagamesBundle\MessageHandler\Batch;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Notification\UniversalEmbed;
use App\CoreBundle\Service\Notification\UnifiedNotificationService;
use App\ElementagamesBundle\Entity\ElementagamesAccount;
use App\ElementagamesBundle\Exception\ElementagamesAuthException;
use App\ElementagamesBundle\Exception\ElementagamesUnavailableException;
use App\ElementagamesBundle\Message\Batch\SessionKeepAliveMessage;
use App\ElementagamesBundle\MessageHandler\Batch\SessionKeepAliveHandler;
use App\ElementagamesBundle\Model\Sdk\ElementaLoginResult;
use App\ElementagamesBundle\Model\Sdk\ElementaSession;
use App\ElementagamesBundle\Repository\ElementagamesAccountRepository;
use App\ElementagamesBundle\Service\ElementagamesSessionKeepAliveService;
use App\ElementagamesBundle\Service\Sdk\ElementaSdkClient;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;

/**
 * Weekly keep-alive of every account, with the real keep-alive service around a stubbed SDK client: the owner is told
 * only when the session state changes, and an outage keeps the account as it was.
 */
class SessionKeepAliveHandlerTest extends TestCase
{
    /** @var list<array{User, UniversalEmbed}> notifications sent */
    private array $sent = [];

    /**
     * @param \Closure(ElementaSession): ElementaLoginResult $fetchCurrentToken answer (or exception) of the SDK per session
     * @param list<ElementagamesAccount>                    $accounts
     */
    private function createHandler(\Closure $fetchCurrentToken, array $accounts = [], ?EntityManagerInterface $entityManager = null, bool $notificationsFail = false): SessionKeepAliveHandler
    {
        $sdk = $this->createStub(ElementaSdkClient::class);
        $sdk->method('fetchCurrentToken')->willReturnCallback($fetchCurrentToken);
        $entityManager ??= $this->createStub(EntityManagerInterface::class);

        $repository = $this->createStub(ElementagamesAccountRepository::class);
        $repository->method('findAll')->willReturn($accounts);

        $notificationService = $this->createStub(UnifiedNotificationService::class);
        $notificationService->method('sendToUser')->willReturnCallback(function (User $user, UniversalEmbed $embed) use ($notificationsFail): void {
            if ($notificationsFail) {
                throw new \RuntimeException('Discord is down');
            }
            $this->sent[] = [$user, $embed];
        });

        return new SessionKeepAliveHandler(
            $repository,
            new ElementagamesSessionKeepAliveService($entityManager, $sdk, new MockClock('2026-12-18 04:30:00')),
            $entityManager,
            $notificationService,
            new NullLogger(),
        );
    }

    private static function createAccount(int $id, bool $refreshFailed = false): ElementagamesAccount
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, 100 + $id);

        $account = (new ElementagamesAccount())
            ->setUser($user)
            ->setAccountUid('88000000000' . $id)
            ->setChannelToken('channel-token-' . $id)
            ->setHeiToken('hei-token-' . $id)
            ->setUdid('udid-' . $id)
            ->setTokenRefreshFailed($refreshFailed);
        (new \ReflectionProperty(ElementagamesAccount::class, 'id'))->setValue($account, $id);

        return $account;
    }

    private static function alive(): \Closure
    {
        return static fn (ElementaSession $session): ElementaLoginResult => new ElementaLoginResult($session->channelToken, $session->heiToken, '', null, new \DateTimeImmutable('@1801267200'));
    }

    private static function refused(): \Closure
    {
        return static fn (): never => throw new ElementagamesAuthException(apiCode: 28);
    }

    /**
     * @return list<?string> titles of the notifications sent
     */
    private function sentTitles(): array
    {
        return array_map(static fn (array $notification): ?string => $notification[1]->getTitle(), $this->sent);
    }

    /**
     * @return iterable<string, array{bool, bool, ?string}>
     */
    public static function provideTransitions(): iterable
    {
        yield 'ok -> failed' => [false, false, 'Elementa Games Session Expired'];
        yield 'failed -> ok' => [true, true, 'Elementa Games Session Restored'];
        yield 'ok -> ok' => [false, true, null];
        yield 'failed -> failed' => [true, false, null];
    }

    #[DataProvider('provideTransitions')]
    public function testOnlyStateChangesAreNotified(bool $previouslyFailed, bool $alive, ?string $expectedTitle): void
    {
        $account = self::createAccount(1, $previouslyFailed);

        $this->createHandler($alive ? self::alive() : self::refused())->processAccount($account);

        self::assertSame(!$alive, $account->isTokenRefreshFailed());
        self::assertSame($expectedTitle !== null ? [$expectedTitle] : [], $this->sentTitles());
        if ($expectedTitle !== null) {
            self::assertSame($account->getUser(), $this->sent[0][0], 'Sent to the owner of the account');
            self::assertStringContainsString('#1', (string) $this->sent[0][1]->getDescription());
        }
    }

    public function testTheExpiredNotificationTellsToLogInAgain(): void
    {
        $this->createHandler(self::refused())->processAccount(self::createAccount(1));

        self::assertStringContainsString('Re-login', (string) $this->sent[0][1]->getDescription());
        self::assertSame(0xED4245, $this->sent[0][1]->getColor());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function providePreviousStates(): iterable
    {
        yield 'healthy account' => [false];
        yield 'already flagged account' => [true];
    }

    #[DataProvider('providePreviousStates')]
    public function testAnOutageKeepsTheAccountStateAndSendsNothing(bool $refreshFailed): void
    {
        $account = self::createAccount(1, $refreshFailed);

        $this->createHandler(static fn (): never => throw new ElementagamesUnavailableException())->processAccount($account);

        self::assertSame($refreshFailed, $account->isTokenRefreshFailed());
        self::assertSame('channel-token-1', $account->getChannelToken());
        self::assertNull($account->getLastTokenRefreshedAt());
        self::assertSame([], $this->sent);
    }

    public function testAnAccountWithoutSessionIsSkipped(): void
    {
        $account = (new ElementagamesAccount())->setUser(new User())->setAccountUid('880000000001')->setUdid('udid-1');
        $calls = 0;

        $this->createHandler(static function () use (&$calls): never {
            ++$calls;

            throw new ElementagamesAuthException();
        })->processAccount($account);

        self::assertSame(0, $calls);
        self::assertFalse($account->isTokenRefreshFailed());
        self::assertSame([], $this->sent);
    }

    public function testAFailingNotificationDoesNotUndoTheNewState(): void
    {
        $account = self::createAccount(1);

        $this->createHandler(self::refused(), notificationsFail: true)->processAccount($account);

        self::assertTrue($account->isTokenRefreshFailed());
    }

    public function testEveryAccountIsProcessedAndSavedOnItsOwn(): void
    {
        $failing = self::createAccount(1);
        $refused = self::createAccount(2);
        $alive = self::createAccount(3, refreshFailed: true);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        // One flush per account that got an answer, before its notification: a later re-login is never overwritten
        // by a flush at the end of the batch, and a retried message does not notify twice
        $entityManager->expects($this->exactly(2))->method('flush');
        $processed = [];

        $handler = $this->createHandler(
            static function (ElementaSession $session) use (&$processed): ElementaLoginResult {
                $processed[] = $session->udid;

                return match ($session->udid) {
                    'udid-1' => throw new \RuntimeException('Unexpected answer'),
                    'udid-2' => throw new ElementagamesAuthException(),
                    default => new ElementaLoginResult($session->channelToken, $session->heiToken, '', null, null),
                };
            },
            [$failing, $refused, $alive],
            $entityManager,
        );

        $handler(new SessionKeepAliveMessage());

        self::assertSame(['udid-1', 'udid-2', 'udid-3'], $processed);
        self::assertFalse($failing->isTokenRefreshFailed(), 'An unexpected error changes nothing');
        self::assertTrue($refused->isTokenRefreshFailed());
        self::assertFalse($alive->isTokenRefreshFailed());
        self::assertSame(['Elementa Games Session Expired', 'Elementa Games Session Restored'], $this->sentTitles());
    }
}
