<?php

namespace App\Tests\MangaBundle\Command;

use App\MangaBundle\Command\MangaScanCommand;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Repository\LibraryRepository;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\MetadataRefreshStarter;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * manga:scan: which libraries it scans, what it prints, the exit code (a broken archive is no failure, or the queue
 * would scan again), and the worker it runs on at night. MangaScannerTest covers the scan.
 */
class MangaScanCommandTest extends TestCase
{
    private const string COVERS = 'manga:covers:warmup --after=0';
    private const array FAILED = ['status' => 'failed', 'error' => 'The folder cannot be reached.'];

    /** @var list<string> the libraries scanned and matched, then the command queued */
    private array $calls = [];

    public function testItPrintsTheResult(): void
    {
        $tester = $this->tester(['Manga' => ['errors' => [['series' => 'A', 'part' => 'Chapter 1', 'error' => 'Broken file.']]]]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('Broken file.', $tester->getDisplay());
        $this->assertStringContainsString('3 series: 2 part(s) added, 1 updated, 4 missing, 1 error(s).', $tester->getDisplay());
    }

    public function testALibraryThatCannotBeReachedDoesNotStopTheOthers(): void
    {
        $tester = $this->tester(['Away' => self::FAILED, 'Manga' => [], 'Manhwa' => []]);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertMatchesRegularExpression('/Away\n-+\s+\[ERROR] The folder cannot be reached\.\s+Manga\n-+\s+\[OK]/', $tester->getDisplay());
        $this->assertSame(['Away', 'Manga', 'match Manga', 'Manhwa', 'match Manhwa', self::COVERS], $this->calls, 'The covers of every library are made once');
    }

    public function testNoCoverToMakeWhenEveryLibraryFailed(): void
    {
        $this->assertSame(Command::FAILURE, $this->tester(['Away' => self::FAILED])->execute([]));
        $this->assertSame(['Away'], $this->calls);
    }

    public function testOneLibrary(): void
    {
        $tester = $this->tester(['Away' => self::FAILED, 'Manga' => []]);

        $this->assertSame(Command::SUCCESS, $tester->execute(['--library' => '2']));
        $this->assertSame(['Manga', 'match Manga', self::COVERS], $this->calls);
    }

    public function testALibraryThatDoesNotExist(): void
    {
        $tester = $this->tester(['Manga' => []]);

        $this->assertSame(Command::FAILURE, $tester->execute(['--library' => '9']));
        $this->assertStringContainsString('Library 9 not found.', $tester->getDisplay());
        $this->assertSame([], $this->calls);
    }

    public function testASiteWithoutLibraries(): void
    {
        $tester = $this->tester([]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]), 'Or the task of the night would fail on every server without manga');
        $this->assertStringContainsString('There are no libraries', $tester->getDisplay());
        $this->assertSame([], $this->calls);
    }

    public function testItRunsAtNightOnTheSharedWorker(): void
    {
        $tasks = new \ReflectionClass(MangaScanCommand::class)->getAttributes(AsCronTask::class);

        $this->assertCount(1, $tasks);
        $this->assertSame(['0 5 * * *', 'core_async'], [$tasks[0]->newInstance()->expression, $tasks[0]->newInstance()->transports]);
    }

    /**
     * @param array<string, array<string, mixed>> $results by library, with the ids from 1: what differs from a scan
     *                                                     without anything to say
     */
    private function tester(array $results): CommandTester
    {
        $libraries = [];
        foreach (array_keys($results) as $name) {
            $id = count($libraries) + 1;
            $libraries[$id] = MangaFixture::library($id, name: $name);
        }
        $repository = $this->createStub(LibraryRepository::class);
        $repository->method('findBy')->willReturn(array_values($libraries));
        $repository->method('find')->willReturnCallback(static fn (int $id): ?Library => $libraries[$id] ?? null);

        $scanner = $this->createStub(MangaScanner::class);
        $scanner->method('scan')->willReturnCallback(function (Library $library) use ($results): array {
            $this->calls[] = $library->getName();

            return $results[$library->getName()] + ['id' => 'a', 'status' => 'completed', 'total' => 3, 'processed' => 3, 'added' => 2, 'updated' => 1, 'missing' => 4, 'errors' => [], 'error' => null];
        });

        $metadata = $this->createStub(MetadataRefreshStarter::class);
        $metadata->method('startNew')->willReturnCallback(function (Library $library): void {
            $this->calls[] = 'match ' . $library->getName();
        });
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (RunCommandMessage $message, array $stamps): Envelope {
            $this->assertSame(['core_async'], $stamps[0]->getTransportNames());
            $this->calls[] = $message->input;

            return new Envelope($message);
        });

        return new CommandTester(new MangaScanCommand($repository, $scanner, $metadata, $bus));
    }
}
