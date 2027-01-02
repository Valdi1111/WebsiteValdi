<?php

namespace App\Tests\BooksBundle\Command;

use App\BooksBundle\Command\BooksReleasesCheckCommand;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Repository\LibraryRepository;
use App\BooksBundle\Service\Metadata\ShelfMetadataRefresher;
use App\BooksBundle\Service\Release\ReleaseChecker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * books:releases:check: every library or one, what it prints, the exit code (an error on one series is no failure, or
 * the queue would run the whole check again), and the worker it runs on at night. ReleaseCheckerTest covers the check.
 */
class BooksReleasesCheckCommandTest extends TestCase
{
    /** @var list<int> */
    private array $checked = [];

    /** @var list<int> */
    private array $matched = [];

    public function testEveryLibrary(): void
    {
        $tester = $this->tester(['unlinked' => [['id' => 5, 'name' => 'World End']], 'errors' => [['id' => 6, 'name' => 'Broken']]]);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame([1, 2], $this->checked);
        $this->assertSame([1, 2], $this->matched, 'Then the shelves that were never looked for on MangaBaka');
        $this->assertStringContainsString('* World End', $tester->getDisplay());
        $this->assertStringContainsString('* Broken', $tester->getDisplay());
        $this->assertStringContainsString('9 of 9 shelves checked, 1 without a series, 1 error(s).', $tester->getDisplay());
    }

    public function testOneLibrary(): void
    {
        $this->assertSame(Command::SUCCESS, $this->tester()->execute(['--library' => 2]));
        $this->assertSame([2], $this->checked);
    }

    public function testAnUnknownLibrary(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--library' => 9]));
        $this->assertStringContainsString('Library 9 not found.', $tester->getDisplay());
        $this->assertSame([], $this->checked);
    }

    public function testAnUnreachableSiteStopsTheOtherLibraries(): void
    {
        $tester = $this->tester(['status' => 'failed', 'error' => 'RanobeDB cannot be reached: try again later.']);

        $this->assertSame(Command::FAILURE, $tester->execute([]));
        $this->assertSame([[1], []], [$this->checked, $this->matched]);
        $this->assertStringContainsString('RanobeDB cannot be reached', $tester->getDisplay());
    }

    public function testItRunsAtNightOnTheSharedWorker(): void
    {
        $tasks = (new \ReflectionClass(BooksReleasesCheckCommand::class))->getAttributes(AsCronTask::class);

        $this->assertCount(1, $tasks);
        $this->assertSame('30 4 * * *', $tasks[0]->newInstance()->expression);
        $this->assertSame('operations_async', $tasks[0]->newInstance()->transports);
    }

    /**
     * @param array<string, mixed> $result what differs from a check without anything to say
     */
    private function tester(array $result = []): CommandTester
    {
        $libraries = [];
        foreach ([1 => 'Manga', 2 => 'Novel'] as $id => $name) {
            $libraries[$id] = (new Library())->setName($name);
            (new \ReflectionProperty(Library::class, 'id'))->setValue($libraries[$id], $id);
        }
        $repository = $this->createStub(LibraryRepository::class);
        $repository->method('findBy')->willReturn(array_values($libraries));
        $repository->method('find')->willReturnCallback(static fn (int $id): ?Library => $libraries[$id] ?? null);
        $checker = $this->createStub(ReleaseChecker::class);
        $checker->method('check')->willReturnCallback(function (Library $library) use ($result): array {
            $this->checked[] = (int) $library->getId();

            return $result + ['id' => 'a', 'status' => 'completed', 'total' => 9, 'processed' => 9, 'with_new' => 0, 'unlinked' => [], 'errors' => [], 'error' => null];
        });

        $refresher = $this->createStub(ShelfMetadataRefresher::class);
        $refresher->method('startNew')->willReturnCallback(function (Library $library): void {
            $this->matched[] = (int) $library->getId();
        });

        return new CommandTester(new BooksReleasesCheckCommand($repository, $checker, $refresher));
    }
}
