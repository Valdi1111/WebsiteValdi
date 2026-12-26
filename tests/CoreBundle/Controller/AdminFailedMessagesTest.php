<?php

namespace App\Tests\CoreBundle\Controller;

use App\AnimeBundle\Message\EpisodeDownloadMessage;
use App\CoreBundle\Entity\Token;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Repository\TokenRepository;
use App\CoreBundle\Repository\UserRepository;
use App\HoyoverseBundle\Message\Profile\SyncPullsPageProfileMessage;
use App\Tests\CoreBundle\InMemoryTokenRepository;
use App\Tests\CoreBundle\InMemoryUserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Stamp\BusNameStamp;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\TrustStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;

/**
 * API of the failed messages in the background jobs admin page (/api/admin/failed-messages) through the whole HTTP
 * stack, without a database: the failure transports and core_async stay in memory, and are emptied before the second
 * request of a test.
 */
class AdminFailedMessagesTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    private const string AUTHKEY = 'S3cretAuthkey';
    private const string RESET_LINK = 'https://example.test/reset-password/S3cretToken';

    protected function setUp(): void
    {
        $this->roles['ROLE_USER'] = self::role('ROLE_USER', 'User', null);
        $this->roles['ROLE_ADMIN'] = self::role('ROLE_ADMIN', 'Admin', null, $this->roles['ROLE_USER']);
        $this->roles['ROLE_SUPER_ADMIN'] = self::role('ROLE_SUPER_ADMIN', 'Super admin', null, $this->roles['ROLE_ADMIN']);
    }

    private function createClientOf(User $user): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $user);

        return $client;
    }

    private function createSuperAdminClient(): KernelBrowser
    {
        return $this->createClientOf($this->createUser(['ROLE_SUPER_ADMIN']));
    }

    private static function apiUrl(string $path = ''): string
    {
        return self::url('games.domain_name', '/api/admin/failed-messages'.$path);
    }

    private static function transport(string $name): InMemoryTransport
    {
        return static::getContainer()->get('messenger.transport.'.$name);
    }

    /**
     * Stores the message as the worker does when it gives up: a stamp for each automatic retry, then those of the failure.
     */
    private static function storeFailed(object $message, string $failureTransport, string $originalTransport, \Throwable $error, int $retries = 0, string $failedAt = '2026-12-20 10:00:00'): void
    {
        $envelope = new Envelope($message, [new BusNameStamp('command_bus')]);
        for ($retry = 1; $retry <= $retries; ++$retry) {
            $envelope = $envelope->with(new DelayStamp(1000), new RedeliveryStamp($retry));
        }

        self::transport($failureTransport)->send($envelope->with(
            ErrorDetailsStamp::create(new HandlerFailedException($envelope, [$error])),
            new SentToFailureTransportStamp($originalTransport),
            new DelayStamp(0),
            new RedeliveryStamp(0, new \DateTimeImmutable($failedAt, new \DateTimeZone('UTC'))),
        ));
    }

    private static function email(): SendEmailMessage
    {
        return new SendEmailMessage(new Email()->from('site@example.test')->to('member@example.test')->subject('Reset your password')->text(self::RESET_LINK));
    }

    /**
     * A message as unserialize() reads it when its class is gone; serialize() writes the name of that class again.
     */
    private static function messageOfAMissingClass(): object
    {
        return unserialize('O:29:"App\CoreBundle\Message\Remove":0:{}');
    }

    public function testListsTheMessagesOfEveryFailureTransportWithoutTheirContent(): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed(self::email(), 'core_failed', 'core_async', new \RuntimeException('Connection refused'), 3);
        self::storeFailed(
            new SyncPullsPageProfileMessage(1, '301', authkey: self::AUTHKEY),
            'core_failed',
            'hoyoverse_pulls',
            // As the HttpClient quotes the URL in its errors
            new \LogicException(sprintf('Failed to fetch gacha logs for Me: Idle timeout reached for "https://api.example.test/getGachaLog?authkey_ver=1&authkey=%s&size=20".', self::AUTHKEY)),
            failedAt: '2026-12-22 10:00:00',
        );
        self::storeFailed(new EpisodeDownloadMessage(7), 'anime_episode_download_failed', 'anime_episode_download', new \RuntimeException('Disk full'), failedAt: '2026-12-21 10:00:00');

        $client->request('GET', self::apiUrl());

        $this->assertResponseIsSuccessful();
        $this->assertSame([
            [
                'id' => '2',
                'failure_transport' => 'core_failed',
                'original_transport' => 'hoyoverse_pulls',
                'message_class' => SyncPullsPageProfileMessage::class,
                'failed_at' => '2026-12-22T10:00:00+00:00',
                'exception_class' => 'LogicException',
                'exception_message' => 'Failed to fetch gacha logs for Me: Idle timeout reached for "https://api.example.test/getGachaLog?authkey_ver=1&authkey=***&size=20".',
                'retry_count' => 0,
            ],
            [
                'id' => '1',
                'failure_transport' => 'anime_episode_download_failed',
                'original_transport' => 'anime_episode_download',
                'message_class' => EpisodeDownloadMessage::class,
                'failed_at' => '2026-12-21T10:00:00+00:00',
                'exception_class' => 'RuntimeException',
                'exception_message' => 'Disk full',
                'retry_count' => 0,
            ],
            [
                'id' => '1',
                'failure_transport' => 'core_failed',
                'original_transport' => 'core_async',
                'message_class' => SendEmailMessage::class,
                'failed_at' => '2026-12-20T10:00:00+00:00',
                'exception_class' => 'RuntimeException',
                'exception_message' => 'Connection refused',
                'retry_count' => 3,
            ],
        ], array_map(static fn (array $message): array => array_diff_key($message, ['exception_details' => null]), self::jsonResponse($client)));
        $this->assertStringNotContainsString('S3cret', (string) $client->getResponse()->getContent());
        $this->assertStringNotContainsString('member@example.test', (string) $client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string, string}> exception message and what the page shows
     */
    public static function exceptionMessagesWithSecrets(): iterable
    {
        yield 'query string' => ['HTTP/2 401 returned for "https://api.example.test/records?lang=en&token=S3cret%2Fa".', 'HTTP/2 401 returned for "https://api.example.test/records?lang=en&token=***".'];
        yield 'telegram bot' => ['Timeout for "https://api.telegram.org/bot123:S3cret/sendMessage".', 'Timeout for "https://api.telegram.org/bot123:***/sendMessage".'];
        yield 'discord webhook' => ['Timeout for "https://discord.com/api/v10/webhooks/42/S3cret/messages/@original".', 'Timeout for "https://discord.com/api/v10/webhooks/42/***/messages/@original".'];
    }

    #[DataProvider('exceptionMessagesWithSecrets')]
    public function testTheSecretsOfTheUrlsAreMasked(string $exceptionMessage, string $expected): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed(self::email(), 'core_failed', 'core_async', new \RuntimeException($exceptionMessage));

        $client->request('GET', self::apiUrl());

        $this->assertSame($expected, self::jsonResponse($client)[0]['exception_message']);
    }

    public function testTheErrorDetailsHoldTheStackTracesOfEveryExceptionWithoutSecrets(): void
    {
        $client = $this->createSuperAdminClient();
        $cause = new \LogicException('Idle timeout reached for "https://api.example.test/records?lang=en&token=S3cret".');
        self::storeFailed(self::email(), 'core_failed', 'core_async', new \RuntimeException('Import failed', previous: $cause));

        $client->request('GET', self::apiUrl());

        $details = self::jsonResponse($client)[0]['exception_details'];
        $this->assertStringStartsWith('LogicException: Idle timeout reached for "https://api.example.test/records?lang=en&token=***". in '.__FILE__, $details);
        $this->assertStringContainsString('Next RuntimeException: Import failed in '.__FILE__, $details);
        $this->assertSame(2, substr_count($details, "\nStack trace:\n#0 "));
        $this->assertStringContainsString(self::class.'->'.__FUNCTION__.'()', $details);
    }

    public function testTheErrorDetailsOfAnErrorStoredWithoutTraceAreItsMessage(): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed(self::email(), 'core_failed', 'core_async', new RecoverableMessageHandlingException('Try again'));

        $client->request('GET', self::apiUrl());

        $this->assertSame(RecoverableMessageHandlingException::class.': Try again', self::jsonResponse($client)[0]['exception_details']);
    }

    public function testListsAMessageWhoseClassNoLongerExists(): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed(self::messageOfAMissingClass(), 'core_failed', 'core_async', new \RuntimeException('Failed before the class was removed'));
        // Not even an envelope: no stamp says where it comes from
        self::transport('core_failed')->send(MessageDecodingFailedException::wrap(['body' => 'S3cret'], 'Could not decode the envelope'));

        $client->request('GET', self::apiUrl());

        $this->assertResponseIsSuccessful();
        [$missingClass, $unreadable] = self::jsonResponse($client);
        $this->assertSame('App\CoreBundle\Message\Remove', $missingClass['message_class']);
        $this->assertSame('Failed before the class was removed', $missingClass['exception_message']);
        $this->assertSame(MessageDecodingFailedException::class, $unreadable['message_class']);
        $this->assertNull($unreadable['failed_at']);
        $this->assertNull($unreadable['exception_details']);
        $this->assertStringNotContainsString('S3cret', (string) $client->getResponse()->getContent());
    }

    public function testRetrySendsTheMessageBackToItsQueue(): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed(self::email(), 'core_failed', 'core_async', new \RuntimeException('Connection refused'), 3);

        $client->request('POST', self::apiUrl('/core_failed/1/retry'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertSame([], self::transport('core_failed')->all());
        // Queued, not handled by the request
        $queued = self::transport('core_async')->getSent();
        $this->assertCount(1, $queued);
        $this->assertEquals(self::email(), $queued[0]->getMessage());
        // All the automatic retries again
        $this->assertSame(0, RedeliveryStamp::getRetryCountFromEnvelope($queued[0]));
    }

    public function testRetryKeepsTheSignatureOfAScheduledCommand(): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed(new RunCommandMessage('anime:cache-refresh anime'), 'core_failed', 'core_async', new \RuntimeException('Failed'));

        $client->request('POST', self::apiUrl('/core_failed/1/retry'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        // Not trusted, it would be queued without a valid signature, and the worker would refuse it
        $this->assertTrue(TrustStamp::isEnvelopeTrusted(self::transport('core_async')->getSent()[0]));
    }

    public function testRetryQueuesAMessageWithoutARouteInsteadOfHandlingIt(): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed(new \stdClass(), 'core_failed', 'core_async', new \RuntimeException('No handler'));

        $client->request('POST', self::apiUrl('/core_failed/1/retry'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertCount(1, self::transport('core_async')->getSent());
    }

    /**
     * @return iterable<string, array{object, string}> message and the queue it failed in
     */
    public static function messagesThatCannotGoBack(): iterable
    {
        yield 'missing class' => [self::messageOfAMissingClass(), 'core_async'];
        yield 'still not readable' => [new MessageDecodingFailedException('Could not decode the envelope', encodedEnvelope: ['body' => 'nope']), 'core_async'];
        yield 'missing queue' => [new \stdClass(), 'removed_queue'];
    }

    #[DataProvider('messagesThatCannotGoBack')]
    public function testAMessageThatCannotGoBackStaysInTheList(object $message, string $originalTransport): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed($message, 'core_failed', $originalTransport, new \RuntimeException('Failed'));

        $client->request('POST', self::apiUrl('/core_failed/1/retry'));

        $this->assertResponseStatusCodeSame(Response::HTTP_CONFLICT);
        $this->assertSame('This message cannot be sent back: it can no longer be read, or its queue no longer exists.', self::jsonResponse($client)['detail']);
        $this->assertSame(1, self::transport('core_failed')->getMessageCount());
        $this->assertSame([], self::transport('core_async')->getSent());
    }

    public function testDeletesAMessageForGood(): void
    {
        $client = $this->createSuperAdminClient();
        self::storeFailed(self::messageOfAMissingClass(), 'core_failed', 'core_async', new \RuntimeException('Failed'));
        self::storeFailed(new EpisodeDownloadMessage(7), 'anime_episode_download_failed', 'anime_episode_download', new \RuntimeException('Failed'));

        $client->request('DELETE', self::apiUrl('/core_failed/1'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, self::transport('core_failed')->getMessageCount());
        $this->assertSame([], self::transport('core_async')->getSent());
        // The same id in the other queue is another message
        $this->assertSame(1, self::transport('anime_episode_download_failed')->getMessageCount());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function requestsOnAMissingMessage(): iterable
    {
        yield 'retry, unknown id' => ['POST', '/core_failed/999/retry'];
        yield 'delete, unknown id' => ['DELETE', '/core_failed/999'];
        // A queue, but not one of failed messages
        yield 'delete, not a failure transport' => ['DELETE', '/core_async/1'];
    }

    #[DataProvider('requestsOnAMissingMessage')]
    public function testAMissingMessageAnswers404(string $method, string $path): void
    {
        $client = $this->createSuperAdminClient();
        self::transport('core_async')->send(new Envelope(self::email()));

        $client->request($method, self::apiUrl($path));

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertSame(1, self::transport('core_async')->getMessageCount());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function apiRequests(): iterable
    {
        yield 'list' => ['GET', ''];
        yield 'retry' => ['POST', '/core_failed/1/retry'];
        yield 'delete' => ['DELETE', '/core_failed/1'];
    }

    #[DataProvider('apiRequests')]
    public function testTheApiAnswers401WhenNotLoggedIn(string $method, string $path): void
    {
        $client = $this->createClientWithoutDatabase();
        self::storeFailed(self::email(), 'core_failed', 'core_async', new \RuntimeException('Failed'));

        $client->request($method, self::apiUrl($path));

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->assertSame(1, self::transport('core_failed')->getMessageCount());
    }

    #[DataProvider('apiRequests')]
    public function testTheApiAnswers403ToAnAdminWhoIsNotASuperAdmin(string $method, string $path): void
    {
        $client = $this->createClientOf($this->createUser(['ROLE_ADMIN']));
        self::storeFailed(self::email(), 'core_failed', 'core_async', new \RuntimeException('Failed'));

        $client->request($method, self::apiUrl($path));

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame(1, self::transport('core_failed')->getMessageCount());
    }

    #[DataProvider('apiRequests')]
    public function testTheApiIsNotReachableWithAnApiTokenOfASuperAdmin(string $method, string $path): void
    {
        $client = $this->createClientWithoutDatabase();
        $user = $this->createUser(['ROLE_SUPER_ADMIN']);
        $users = new InMemoryUserRepository();
        $users->add($user);
        static::getContainer()->set(UserRepository::class, $users);
        $tokens = new InMemoryTokenRepository();
        static::getContainer()->set(TokenRepository::class, $tokens);
        $token = Token::createFor($user, 'Script');
        $tokens->save($token);
        self::storeFailed(self::email(), 'core_failed', 'core_async', new \RuntimeException('Failed'));

        $client->request($method, self::apiUrl($path), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token->getAccessToken()]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('Manage the failed messages from the admin page, not with an API token.', self::jsonResponse($client)['detail']);
        $this->assertSame(1, self::transport('core_failed')->getMessageCount());
    }
}
