<?php

namespace App\Tests\CoreBundle\Controller;

use App\AnimeBundle\Message\EpisodeDownloadMessage;
use App\CoreBundle\Entity\Token;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Repository\TokenRepository;
use App\CoreBundle\Repository\UserRepository;
use App\CoreBundle\Service\Admin\WorkerProcessReader;
use App\Tests\CoreBundle\FakeProcDirTrait;
use App\Tests\CoreBundle\InMemoryTokenRepository;
use App\Tests\CoreBundle\InMemoryUserRepository;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\WorkerRestarter;
use Symfony\Component\Mime\Email;

/**
 * API of the workers and the queues in the background jobs admin page (/api/admin/background-jobs) through the whole HTTP
 * stack, without a database: the rows of the Messenger table are in $notDelivered and $delivered, the processes in a fake /proc.
 */
class AdminBackgroundJobsTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use FakeProcDirTrait;
    use WithoutDatabaseClientTrait;

    /** @var list<array<string, mixed>> */
    private array $notDelivered = [];
    /** @var list<array<string, mixed>> */
    private array $delivered = [];
    private ArrayAdapter $restartSignals;

    protected function setUp(): void
    {
        self::mockTime('2026-12-26 12:00:00 UTC');
        $this->roles['ROLE_USER'] = self::role('ROLE_USER', 'User', null);
        $this->roles['ROLE_ADMIN'] = self::role('ROLE_ADMIN', 'Admin', null, $this->roles['ROLE_USER']);
        $this->roles['ROLE_SUPER_ADMIN'] = self::role('ROLE_SUPER_ADMIN', 'Super admin', null, $this->roles['ROLE_ADMIN']);
    }

    private function createBackgroundJobsClient(): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        $container = static::getContainer();

        $connection = $this->createStub(Connection::class);
        $connection->method('fetchAllAssociative')->willReturnCallback(
            fn (string $sql): array => str_contains($sql, 'delivered_at IS NULL') ? $this->notDelivered : $this->delivered,
        );
        $container->set('doctrine.dbal.default_connection', $connection);
        $container->set(WorkerProcessReader::class, new WorkerProcessReader(
            $container->getParameter('kernel.project_dir'),
            $container->get(ParameterBagInterface::class),
            $this->createProcDir(),
        ));
        $this->restartSignals = new ArrayAdapter();
        $container->set('messenger.worker_restarter', new WorkerRestarter($this->restartSignals));

        return $client;
    }

    private function createClientOf(User $user): KernelBrowser
    {
        $client = $this->createBackgroundJobsClient();
        $this->logIn($client, $user);

        return $client;
    }

    private static function apiUrl(string $path = ''): string
    {
        return self::url('games.domain_name', '/api/admin/background-jobs'.$path);
    }

    private static function transport(string $name): InMemoryTransport
    {
        return static::getContainer()->get('messenger.transport.'.$name);
    }

    private static function email(): SendEmailMessage
    {
        return new SendEmailMessage(new Email()->from('site@example.test')->to('member@example.test')->subject('Reset your password')->text('S3cret'));
    }

    /**
     * @return array<string, mixed>
     */
    private static function get(KernelBrowser $client): array
    {
        $client->request('GET', self::apiUrl());
        self::assertResponseIsSuccessful();

        return self::jsonResponse($client);
    }

    public function testListsTheWorkersOfProgramsListWithTheirProcesses(): void
    {
        $client = $this->createClientOf($this->createUser(['ROLE_SUPER_ADMIN']));
        $buildTime = static::getContainer()->getParameterBag()->get('container.build_time') - self::BOOT_TIME;
        $this->addProcess(10, self::workerCommandLine('core_chat', 'core_async', '-vv', '--limit=100', '--time-limit=3600'), $buildTime + 60);
        $this->addProcess(11, self::workerCommandLine('anime_episode_download', '-vv'), $buildTime - 60);
        $this->addProcess(12, self::workerCommandLine('anime_episode_download', '-vv'), $buildTime + 60);
        $this->addProcess(13, self::workerCommandLine('scheduler_.*', '-vv'), $buildTime + 60);
        // Started by hand, or by a Supervisor configuration of before the last release
        $this->addProcess(14, self::workerCommandLine('hoyoverse', '--limit', '100'), $buildTime + 60);
        $this->addProcess(15, self::workerCommandLine('removed_queue'), $buildTime + 60);

        $workers = self::get($client)['workers'];

        $names = array_column($workers, 'name');
        $this->assertSame('website-messenger-core', $names[0]);
        $this->assertSame([null, null], array_slice($names, -2));
        $this->assertSame([
            'name' => 'website-messenger-core',
            'queues' => ['core_chat', 'core_async'],
            'expected' => 1,
            'processes' => [[
                'pid' => 10,
                'started_at' => gmdate('Y-m-d\TH:i:s+00:00', self::BOOT_TIME + $buildTime + 60),
                'memory' => 52428800,
                'outdated' => false,
            ]],
        ], $workers[0]);

        $workersByName = array_column(array_slice($workers, 0, -2), null, 'name');
        $downloads = $workersByName['website-messenger-anime-episode-download'];
        $this->assertSame(6, $downloads['expected']);
        $this->assertSame([11 => true, 12 => false], array_column($downloads['processes'], 'outdated', 'pid'));
        $games = $workersByName['website-messenger-games'];
        $this->assertSame(['elementagames', 'perfectworld', 'kurogames', 'gryphline', 'hoyoverse'], $games['queues']);
        $this->assertSame([], $games['processes']);
        $scheduler = $workersByName['website-scheduler-all'];
        $this->assertContains('scheduler_default', $scheduler['queues']);
        $this->assertSame([13], array_column($scheduler['processes'], 'pid'));

        [$byHand, $ofARemovedQueue] = array_slice($workers, -2);
        $this->assertSame([['hoyoverse'], 0, [14]], [$byHand['queues'], $byHand['expected'], array_column($byHand['processes'], 'pid')]);
        $this->assertSame([[], 0, [15]], [$ofARemovedQueue['queues'], $ofARemovedQueue['expected'], array_column($ofARemovedQueue['processes'], 'pid')]);
    }

    public function testListsTheQueuesWithTheirMessages(): void
    {
        $client = $this->createClientOf($this->createUser(['ROLE_SUPER_ADMIN']));
        self::transport('core_async')->send(new Envelope(self::email()));
        $this->notDelivered = [['queue_name' => 'core_async', 'waiting' => '3', 'not_due' => '1', 'oldest_available_at' => '2026-12-26 11:50:00']];
        $this->delivered = [
            ['id' => 1, 'queue_name' => 'core_async', 'available_at' => '2026-12-26 11:20:00', 'delivered_at' => '2026-12-26 11:20:00'],
            // Its redeliver_timeout is 30 minutes, not the default hour: the message waits for a worker again
            ['id' => 2, 'queue_name' => 'anime_episode_download', 'available_at' => '2026-12-26 11:20:00', 'delivered_at' => '2026-12-26 11:20:00'],
        ];
        self::transport('core_failed')->send(new Envelope(self::email(), [new SentToFailureTransportStamp('core_async')]));
        self::transport('core_failed')->send(MessageDecodingFailedException::wrap(['body' => 'S3cret'], 'Could not decode the envelope'));
        self::transport('anime_episode_download_failed')->send(new Envelope(new EpisodeDownloadMessage(7), [new SentToFailureTransportStamp('anime_episode_download')]));

        $response = self::get($client);

        $this->assertSame(['workers', 'queues', 'failed_total'], array_keys($response));
        $this->assertSame(3, $response['failed_total']);
        $this->assertSame([
            'name' => 'core_async',
            'waiting' => 3,
            'oldest_waiting_at' => '2026-12-26T11:50:00+00:00',
            'delayed' => 1,
            'failed' => 1,
            'running' => [['message_class' => SendEmailMessage::class, 'started_at' => '2026-12-26T11:20:00+00:00']],
        ], $response['queues'][1]);
        $queues = array_column($response['queues'], null, 'name');
        $this->assertSame(['core_chat', 'core_async', 'operations_async'], array_slice(array_keys($queues), 0, 3), 'In the order of programs.list');
        $this->assertSame([
            'name' => 'anime_episode_download',
            'waiting' => 1,
            'oldest_waiting_at' => '2026-12-26T11:20:00+00:00',
            'delayed' => 0,
            'failed' => 1,
            'running' => [],
        ], $queues['anime_episode_download']);
        $this->assertNull($queues['hoyoverse']['oldest_waiting_at']);
        $this->assertArrayNotHasKey('core_failed', $queues);
        $this->assertStringNotContainsString('S3cret', (string) $client->getResponse()->getContent());
    }

    public function testRestartAsksTheWorkersOfTheProgramToStop(): void
    {
        $client = $this->createClientOf($this->createUser(['ROLE_SUPER_ADMIN']));

        $client->request('POST', self::apiUrl('/workers/website-messenger-games-redeem/restart'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        // The keys of the transports: the one without a name would stop every worker
        $this->assertSame(['workers.restart_requested_timestamp.gryphline_redeem', 'workers.restart_requested_timestamp.hoyoverse_redeem'], array_keys($this->restartSignals->getValues()));
    }

    public function testRestartExpandsTheRegularExpressionOfTheScheduler(): void
    {
        $client = $this->createClientOf($this->createUser(['ROLE_SUPER_ADMIN']));

        $client->request('POST', self::apiUrl('/workers/website-scheduler-all/restart'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $keys = array_keys($this->restartSignals->getValues());
        $this->assertContains('workers.restart_requested_timestamp.scheduler_default', $keys);
        $this->assertSame($keys, array_values(preg_grep('/^workers\.restart_requested_timestamp\.scheduler_\w+$/', $keys)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function namesOfNoWorker(): iterable
    {
        yield 'unknown' => ['website-messenger-nope'];
        yield 'queue instead of program' => ['core_async'];
        yield 'program that is not a Messenger worker' => ['website-node-services'];
    }

    #[DataProvider('namesOfNoWorker')]
    public function testRestartAnswers404ForAWorkerThatIsNotInProgramsList(string $name): void
    {
        $client = $this->createClientOf($this->createUser(['ROLE_SUPER_ADMIN']));

        $client->request('POST', self::apiUrl('/workers/'.$name.'/restart'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertSame([], $this->restartSignals->getValues());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function apiRequests(): iterable
    {
        yield 'overview' => ['GET', ''];
        yield 'restart' => ['POST', '/workers/website-messenger-core/restart'];
    }

    #[DataProvider('apiRequests')]
    public function testTheApiAnswers401WhenNotLoggedIn(string $method, string $path): void
    {
        $client = $this->createBackgroundJobsClient();

        $client->request($method, self::apiUrl($path));

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        $this->assertSame([], $this->restartSignals->getValues());
    }

    #[DataProvider('apiRequests')]
    public function testTheApiAnswers403ToAnAdminWhoIsNotASuperAdmin(string $method, string $path): void
    {
        $client = $this->createClientOf($this->createUser(['ROLE_ADMIN']));

        $client->request($method, self::apiUrl($path));

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame([], $this->restartSignals->getValues());
    }

    #[DataProvider('apiRequests')]
    public function testTheApiIsNotReachableWithAnApiTokenOfASuperAdmin(string $method, string $path): void
    {
        $client = $this->createBackgroundJobsClient();
        $user = $this->createUser(['ROLE_SUPER_ADMIN']);
        $users = new InMemoryUserRepository();
        $users->add($user);
        static::getContainer()->set(UserRepository::class, $users);
        $tokens = new InMemoryTokenRepository();
        static::getContainer()->set(TokenRepository::class, $tokens);
        $token = Token::createFor($user, 'Script');
        $tokens->save($token);

        $client->request($method, self::apiUrl($path), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token->getAccessToken()]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('Manage the background jobs from the admin page, not with an API token.', self::jsonResponse($client)['detail']);
        $this->assertSame([], $this->restartSignals->getValues());
    }
}
