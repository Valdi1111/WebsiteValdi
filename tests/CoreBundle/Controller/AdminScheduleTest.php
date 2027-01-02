<?php

namespace App\Tests\CoreBundle\Controller;

use App\CoreBundle\Entity\Token;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Repository\TokenRepository;
use App\CoreBundle\Repository\UserRepository;
use App\GryphlineBundle\Message\Batch\WeekliesReminderBatchMessage;
use App\Tests\CoreBundle\InMemoryTokenRepository;
use App\Tests\CoreBundle\InMemoryUserRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Scheduler\Generator\Checkpoint;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;

/**
 * API of the scheduled tasks (/api/admin/background-jobs/schedule) through the whole HTTP stack, without a database. The
 * tasks are the real ones of the site; ScheduledRunRecorderTest covers their last run.
 */
class AdminScheduleTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use WithoutDatabaseClientTrait;

    /** Command line of the task that runs every five minutes, as the scheduler builds it */
    private const string CHECK_NEW_EPISODES = 'anime:check-new-episodes';

    protected function setUp(): void
    {
        $this->roles['ROLE_USER'] = self::role('ROLE_USER', 'User', null);
        $this->roles['ROLE_ADMIN'] = self::role('ROLE_ADMIN', 'Admin', null, $this->roles['ROLE_USER']);
        $this->roles['ROLE_SUPER_ADMIN'] = self::role('ROLE_SUPER_ADMIN', 'Super admin', null, $this->roles['ROLE_ADMIN']);
        self::mockTime(new \DateTimeImmutable('2026-12-26 18:55:30', new \DateTimeZone('Europe/Rome')));
    }

    private function createClientOf(User $user): KernelBrowser
    {
        $client = $this->createClientWithoutDatabase();
        static::getContainer()->get('core.scheduled_runs.cache')->clear();
        $this->logIn($client, $user);

        return $client;
    }

    private function createSuperAdminClient(): KernelBrowser
    {
        return $this->createClientOf($this->createUser(['ROLE_SUPER_ADMIN']));
    }

    private static function apiUrl(string $path = ''): string
    {
        return self::url('games.domain_name', '/api/admin/background-jobs/schedule'.$path);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function requestTasks(KernelBrowser $client): array
    {
        $client->request('GET', self::apiUrl());
        self::assertResponseIsSuccessful();

        return self::jsonResponse($client);
    }

    /**
     * @param list<array<string, mixed>> $tasks
     *
     * @return array<string, mixed>
     */
    private static function task(array $tasks, string $messageClass, string $detail): array
    {
        $task = array_find($tasks, static fn (array $task): bool => $task['message_class'] === $messageClass && $task['detail'] === $detail);
        self::assertNotNull($task);

        return $task;
    }

    /**
     * Stores the time of the last run of a schedule, as its worker does.
     */
    private static function storeCheckpoint(string $schedule, string $time, string $timezone): void
    {
        new Checkpoint('scheduler_checkpoint_'.$schedule, null, static::getContainer()->get('cache.scheduler'))
            ->save(new \DateTimeImmutable($time)->setTimezone(new \DateTimeZone($timezone)), 0);
    }

    public function testListsTheTasksOfEveryScheduleByNextRun(): void
    {
        $tasks = self::requestTasks($this->createSuperAdminClient());

        $schedules = array_values(array_unique(array_column($tasks, 'schedule')));
        sort($schedules);
        $this->assertSame(['default', 'elementagames', 'gryphline', 'hoyoverse', 'kurogames', 'perfectworld'], $schedules);
        $nextRuns = array_map(static fn (array $task): int => new \DateTimeImmutable($task['next_run_at'])->getTimestamp(), $tasks);
        $sorted = $nextRuns;
        sort($sorted);
        $this->assertSame($sorted, $nextRuns);

        $command = self::task($tasks, RunCommandMessage::class, self::CHECK_NEW_EPISODES);
        $this->assertSame([
            'schedule' => 'default',
            'id' => $command['id'],
            'message_class' => RunCommandMessage::class,
            'detail' => self::CHECK_NEW_EPISODES,
            'trigger' => '*/5 * * * *',
            'timezone' => null,
            'queue' => 'operations_async',
            'next_run_at' => '2026-12-26T19:00:00+01:00',
            'overdue' => false,
            'last_run' => null,
        ], $command);
        $regional = self::task($tasks, WeekliesReminderBatchMessage::class, 'SEA');
        $this->assertSame([
            'schedule' => 'gryphline',
            'id' => $regional['id'],
            'message_class' => WeekliesReminderBatchMessage::class,
            'detail' => 'SEA',
            'trigger' => '0 12 * * 0',
            'timezone' => 'Asia/Shanghai',
            'queue' => 'gryphline',
            'next_run_at' => '2026-12-27T12:00:00+08:00',
            'overdue' => false,
            'last_run' => null,
        ], $regional);
    }

    /**
     * "Run now" relies on it: the bus handles a message that has no queue in the web request.
     */
    public function testEveryTaskNamesAQueue(): void
    {
        $queues = array_unique(array_column(self::requestTasks($this->createSuperAdminClient()), 'queue'));

        $this->assertNotContains(null, $queues);
        foreach ($queues as $queue) {
            $this->assertTrue(static::getContainer()->has('messenger.transport.'.$queue), (string) $queue);
        }
    }

    /**
     * @return iterable<string, array{string, string, bool, string, bool}> time of the last run, then the next run and
     *                                                                     whether it is overdue, for the task of every
     *                                                                     five minutes and for the one of midnight
     */
    public static function checkpoints(): iterable
    {
        yield 'running' => ['2026-12-26T18:55:00+01:00', '2026-12-26T19:00:00+01:00', false, '2026-12-27T00:00:00+01:00', false];
        yield 'due less than a minute ago' => ['2026-12-26T18:50:00+01:00', '2026-12-26T18:55:00+01:00', false, '2026-12-27T00:00:00+01:00', false];
        yield 'stopped' => ['2026-12-25T18:00:00+01:00', '2026-12-25T18:05:00+01:00', true, '2026-12-26T00:00:00+01:00', true];
    }

    #[DataProvider('checkpoints')]
    public function testTheNextRunIsCountedFromTheLastRunOfTheScheduler(string $lastRun, string $nextCheck, bool $checkOverdue, string $nextRefresh, bool $refreshOverdue): void
    {
        $client = $this->createSuperAdminClient();
        // The timezone of a checkpoint is the one of the task that ran last: it must not move the tasks that have none
        self::storeCheckpoint('default', $lastRun, 'Asia/Shanghai');

        $tasks = self::requestTasks($client);

        $check = self::task($tasks, RunCommandMessage::class, self::CHECK_NEW_EPISODES);
        $this->assertSame([$nextCheck, $checkOverdue], [$check['next_run_at'], $check['overdue']]);
        $refresh = self::task($tasks, RunCommandMessage::class, "'anime:cache-refresh' --tracker=main");
        $this->assertSame([$nextRefresh, $refreshOverdue], [$refresh['next_run_at'], $refresh['overdue']]);
    }

    public function testRunNowQueuesTheTaskAndKeepsItsNextRun(): void
    {
        $client = $this->createSuperAdminClient();
        self::storeCheckpoint('default', '2026-12-26T18:55:00+01:00', 'Europe/Rome');
        $task = self::task(self::requestTasks($client), RunCommandMessage::class, self::CHECK_NEW_EPISODES);

        $client->request('POST', self::apiUrl('/default/'.$task['id'].'/run'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        // Queued, not run by the request
        $queued = self::getQueuedMessages('operations_async');
        $this->assertCount(1, $queued);
        $this->assertEquals(new RunCommandMessage(self::CHECK_NEW_EPISODES), $queued[0]->getMessage());
        $context = $queued[0]->last(ScheduledStamp::class)->messageContext;
        $this->assertSame(['default', $task['id']], [$context->name, $context->id]);
        $this->assertSame($task, self::task(self::requestTasks($client), RunCommandMessage::class, self::CHECK_NEW_EPISODES));
    }

    public function testRunNowQueuesTheMessageOfTheChosenRegion(): void
    {
        $client = $this->createSuperAdminClient();
        $queue = new InMemoryTransport();
        static::getContainer()->set('messenger.transport.gryphline', $queue);
        $task = self::task(self::requestTasks($client), WeekliesReminderBatchMessage::class, 'SEA');

        $client->request('POST', self::apiUrl('/gryphline/'.$task['id'].'/run'));

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);
        $this->assertCount(1, $queue->getSent());
        $this->assertEquals(new WeekliesReminderBatchMessage('SEA'), $queue->getSent()[0]->getMessage());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function missingTasks(): iterable
    {
        yield 'unknown schedule' => ['/unknown/00000000/run'];
        yield 'unknown id' => ['/default/00000000/run'];
    }

    #[DataProvider('missingTasks')]
    public function testAMissingTaskAnswers404(string $path): void
    {
        $client = $this->createSuperAdminClient();

        $client->request('POST', self::apiUrl($path));

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertSame('This task is no longer in the schedule.', self::jsonResponse($client)['detail']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function apiRequests(): iterable
    {
        yield 'list' => ['GET', ''];
        yield 'run' => ['POST', '/default/%s/run'];
    }

    /**
     * The path with the id of a real task, so that only the access rules can refuse the request.
     */
    private static function pathOfARealTask(string $path): string
    {
        return sprintf($path, static::getContainer()->get('scheduler.provider.default')->getSchedule()->getRecurringMessages()[0]->getId());
    }

    #[DataProvider('apiRequests')]
    public function testTheApiAnswers401WhenNotLoggedIn(string $method, string $path): void
    {
        $client = $this->createClientWithoutDatabase();

        $client->request($method, self::apiUrl(self::pathOfARealTask($path)));

        $this->assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
        self::assertQueuedMessageCount(0, 'operations_async');
    }

    #[DataProvider('apiRequests')]
    public function testTheApiAnswers403ToAnAdminWhoIsNotASuperAdmin(string $method, string $path): void
    {
        $client = $this->createClientOf($this->createUser(['ROLE_ADMIN']));

        $client->request($method, self::apiUrl(self::pathOfARealTask($path)));

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        self::assertQueuedMessageCount(0, 'operations_async');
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

        $client->request($method, self::apiUrl(self::pathOfARealTask($path)), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token->getAccessToken()]);

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('Manage the background jobs from the admin page, not with an API token.', self::jsonResponse($client)['detail']);
        self::assertQueuedMessageCount(0, 'operations_async');
    }
}
