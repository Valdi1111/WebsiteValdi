<?php

namespace App\Tests\GamesBundle\Service\Timeline;

use App\GamesBundle\Service\Timeline\TimelineUpdater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * The timeline_update task of the providers, and the readers it runs.
 */
class TimelineTasksTest extends KernelTestCase
{
    /**
     * @return iterable<string, array{string, array<string, list<string>>}> kinds of entries by game
     */
    public static function providers(): iterable
    {
        yield 'HoYoverse' => ['hoyoverse', ['gi' => ['banner', 'event'], 'hi3' => ['banner', 'event'], 'hsr' => ['banner', 'event'], 'tot' => ['banner', 'event'], 'zzz' => ['banner', 'event']]];
        yield 'Gryphline' => ['gryphline', ['ake' => ['banner', 'event']]];
        yield 'Kuro Games' => ['kurogames', ['ww' => ['banner', 'event']]];
        yield 'Perfect World' => ['perfectworld', ['nte' => ['banner', 'event']]];
        yield 'Elementa Games' => ['elementagames', ['sp' => ['banner', 'event']]];
    }

    /**
     * @param array<string, list<string>> $games
     */
    #[DataProvider('providers')]
    public function testEachProviderReadsItsGamesAfterTheCatalogs(string $provider, array $games): void
    {
        $container = static::getContainer();
        $this->assertSame('30 6 * * *', $container->getParameter($provider . '.task.timeline_update.cron'));

        $readers = new \ReflectionProperty(TimelineUpdater::class, 'readers')->getValue($container->get(TimelineUpdater::class));
        $kinds = [];
        foreach ($readers as $reader) {
            // Two readers of the same kind would remove the entries of each other
            foreach ($reader->getProvider() === $provider ? $reader->getKinds() : [] as $kind) {
                $kinds[$reader->getGame()][] = $kind->value;
            }
        }
        array_walk($kinds, static fn (array &$values): bool => sort($values));
        ksort($kinds);
        $this->assertSame($games, $kinds);
    }

    #[TestWith(['hoyoverse'])]
    #[TestWith(['gryphline'])]
    #[TestWith(['kurogames'])]
    #[TestWith(['perfectworld'])]
    #[TestWith(['elementagames'])]
    public function testTheTaskUpdatesItsProvider(string $provider): void
    {
        $container = static::getContainer();
        $updater = $this->createMock(TimelineUpdater::class);
        $updater->expects($this->once())->method('update')->with($provider)->willReturn([]);
        $container->set(TimelineUpdater::class, $updater);

        $message = $container->getParameter($provider . '.task.timeline_update.message_class');
        // As a worker does: the handler runs here, and not in the queue
        $container->get(MessageBusInterface::class)->dispatch(new $message(), [new ReceivedStamp($provider)]);
    }

    public function testCommand(): void
    {
        $updater = $this->createStub(TimelineUpdater::class);
        $updater->method('update')->willReturnCallback(static fn (?string $provider): array => match ($provider) {
            null => ['hsr' => 11, 'ake' => 100],
            'gryphline' => throw new \RuntimeException('ake: down'),
            default => [],
        });
        static::getContainer()->set(TimelineUpdater::class, $updater);
        $tester = new CommandTester(new Application(static::$kernel)->find('games:timeline:update'));

        $this->assertSame(0, $tester->execute([]));
        $this->assertMatchesRegularExpression('/hsr\s+11\s/', $tester->getDisplay());
        $this->assertSame(1, $tester->execute(['--provider' => 'gryphline']));
        $this->assertStringContainsString('ake: down', $tester->getDisplay());
        $this->assertSame(2, $tester->execute(['--provider' => 'unknown']));
    }
}
