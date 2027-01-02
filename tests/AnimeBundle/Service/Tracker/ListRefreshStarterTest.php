<?php

namespace App\Tests\AnimeBundle\Service\Tracker;

use App\AnimeBundle\Service\Tracker\ListRefreshProgress;
use App\AnimeBundle\Service\Tracker\ListRefreshStarter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * One refresh of the list of a tracker at a time, and the user name that changes while one waits or runs.
 */
class ListRefreshStarterTest extends TestCase
{
    /** @var list<array{RunCommandMessage, list<string>}> messages and their transports */
    private array $sent = [];
    private ListRefreshProgress $progress;
    private ListRefreshStarter $starter;

    protected function setUp(): void
    {
        $this->progress = new ListRefreshProgress(new ArrayAdapter());
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message, array $stamps): Envelope {
            $this->sent[] = [$message, $stamps[0] instanceof TransportNamesStamp ? $stamps[0]->getTransportNames() : []];

            return new Envelope($message);
        });
        $this->starter = new ListRefreshStarter($this->progress, $bus);
    }

    public function testOneAtATimeForEachTracker(): void
    {
        $refresh = $this->starter->start('anilist');

        self::assertSame('queued', $refresh['status']);
        self::assertEquals([[new RunCommandMessage('anime:cache-refresh --tracker anilist', throwOnFailure: false), ['operations_async']]], $this->sent);

        self::assertSame($refresh, $this->starter->start('anilist'), 'The one that waits');
        $running = $this->progress->of('anilist')->start();
        self::assertSame($running, $this->starter->start('anilist'), 'The one that runs');
        self::assertCount(1, $this->sent);

        $this->starter->start('myanimelist');
        self::assertCount(2, $this->sent, 'The other tracker does not wait for it');

        $this->progress->of('anilist')->save(['status' => 'failed'] + $running);
        self::assertNotSame($refresh['id'], $this->starter->start('anilist')['id']);
        self::assertCount(3, $this->sent);
    }

    public function testANewUserNameWhileOneWaits(): void
    {
        $this->starter->start('anilist');

        $this->starter->start('anilist', userChanged: true);

        self::assertCount(1, $this->sent, 'It reads the new name when it starts');
    }

    public function testANewUserNameWhileOneRuns(): void
    {
        $this->starter->start('anilist');
        $running = $this->progress->of('anilist')->start();

        self::assertSame($running, $this->starter->start('anilist', userChanged: true));

        self::assertCount(2, $this->sent, 'The one that runs may have the list of the old user');
        self::assertSame($running, $this->progress->of('anilist')->get(), 'It goes on as it was');
    }
}
