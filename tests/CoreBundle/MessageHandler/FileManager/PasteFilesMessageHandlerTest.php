<?php

namespace App\Tests\CoreBundle\MessageHandler\FileManager;

use App\CoreBundle\Message\FileManager\PasteFilesMessage;
use App\CoreBundle\MessageHandler\FileManager\PasteFilesMessageHandler;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\FileManager\FileMover;
use App\CoreBundle\Service\FileManager\PasteProgress;
use App\Tests\CoreBundle\InMemoryFileTagRepository;
use App\Tests\CoreBundle\InMemoryOpenedFileRepository;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

/**
 * A paste on the worker, as the panel shows it: its steps, the files that cannot be copied, "Stop", a disk that is not
 * there, and a message that is given again after a worker was killed.
 */
class PasteFilesMessageHandlerTest extends TestCase
{
    private const string ID = '0b7a3f0e-5f0c-4a55-9d0a-3d0f6a1c2b11';
    private const int MB = 1024 ** 2;

    private string $root;
    private Filesystem $fs;
    private ArrayAdapter $states;
    private ActivityLog $log;
    private PasteProgress $pastes;
    private PasteFilesMessageHandler $handler;

    /** @var list<array<string, mixed>> the rows that the open pages got */
    private array $told = [];
    /** @var (\Closure(array<string, mixed>): mixed)|null called with each of them */
    private ?\Closure $onUpdate = null;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->root = sys_get_temp_dir() . '/core-paste-' . bin2hex(random_bytes(4));
        $this->fs->mkdir([$this->root . '/from', $this->root . '/to']);

        // The publisher leaves out the steps that are close to each other: here none is
        $now = 0;
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturnCallback(static function () use (&$now): \DateTimeImmutable {
            return new \DateTimeImmutable('@' . $now += 3);
        });
        $locks = new LockFactory(new InMemoryStore());
        $this->log = new ActivityLog(new ArrayAdapter(), $locks, new Clock());
        $hub = $this->createStub(HubInterface::class);
        $hub->method('publish')->willReturnCallback(function (Update $update): string {
            $this->told[] = $row = json_decode($update->getData(), true)['activity'];
            ($this->onUpdate ?? static fn () => null)($row);

            return 'urn:uuid:test';
        });
        $this->pastes = new PasteProgress($this->states = new ArrayAdapter(), new ActivityPublisher($this->log, $hub, $clock, new NullLogger()));
        $this->handler = new PasteFilesMessageHandler(new FileMover($locks, new InMemoryOpenedFileRepository(), new InMemoryFileTagRepository()->service(), new NullLogger()), $this->pastes, $this->log);
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->root);
    }

    public function testTheStepsInBytes(): void
    {
        $this->handle($this->paste(['/from/a.mkv' => 40, '/from/b.mkv' => 10]));

        self::assertSame([
            ['queued', 0], ['running', 0],
            // A chunk is 32 MB
            ['running', 32], ['running', 40], ['running', 50], ['completed', 50],
        ], array_map(static fn (array $row): array => [$row['status'], $row['processed'] / self::MB], $this->told));
        $row = array_last($this->told);
        self::assertSame(['Copy 2 files', 50 * self::MB, true, null, 0, false], [$row['title'], $row['total'], $row['in_bytes'], $row['result'], $row['errors_count'], $row['has_details']]);
        self::assertSame(['.', '..', 'a.mkv', 'b.mkv'], scandir($this->root . '/to'));
    }

    public function testAFileThatCannotBeCopiedDoesNotStopTheOthers(): void
    {
        $paste = $this->paste(['/from/a.mkv' => 1, '/from/b.mkv' => 2, '/from/c.mkv' => 3], move: true);
        $this->fs->remove($this->root . '/from/a.mkv');
        $this->fs->dumpFile($this->root . '/to/b.mkv', 'of someone else');

        $this->handle($paste);

        $row = $this->row();
        self::assertSame(['Move 3 files', 'completed', 6 * self::MB, 2, '1 of 3 moved'], [$row['title'], $row['status'], $row['processed'], $row['errors_count'], $row['result']]);
        self::assertSame([['title' => 'Errors', 'items' => [
            ['text' => '/from/a.mkv: It is no longer there, or the server cannot read it.', 'link' => null],
            ['text' => '/from/b.mkv: A file with this name already exists in destination!', 'link' => null],
        ]]], $this->log->details(ActivitySite::Videos, self::ID));
        self::assertSame(['.', '..', 'b.mkv'], scandir($this->root . '/from'));
        self::assertSame('of someone else', file_get_contents($this->root . '/to/b.mkv'));
        self::assertSame(3 * self::MB, filesize($this->root . '/to/c.mkv'));
    }

    public function testStoppedInTheMiddleOfAFile(): void
    {
        $this->onUpdate = fn (array $row): bool => $row['processed'] === 33 * self::MB && $this->log->stop(ActivitySite::Videos, self::ID);

        $this->handle($this->paste(['/from/a.mkv' => 1, '/from/b.mkv' => 70, '/from/c.mkv' => 1], move: true));

        $row = $this->row();
        self::assertSame(['stopped', 33 * self::MB, '1 of 3 moved', 0, null], [$row['status'], $row['processed'], $row['result'], $row['errors_count'], $row['error']]);
        self::assertSame(['.', '..', 'a.mkv'], scandir($this->root . '/to'), 'What was done stays');
        self::assertSame(['.', '..', 'b.mkv', 'c.mkv'], scandir($this->root . '/from'));
    }

    public function testStoppedWhileItWaits(): void
    {
        $paste = $this->paste(['/from/a.mkv' => 1]);
        $this->pastes->of($paste)->queue();
        self::assertTrue($this->log->stop(ActivitySite::Videos, self::ID));

        ($this->handler)($paste);

        self::assertSame(['stopped', null], [$this->row()['status'], $this->row()['started_at']]);
        self::assertSame(['.', '..'], scandir($this->root . '/to'));
    }

    public function testADiskThatGoesAwayEndsTheRun(): void
    {
        $paste = $this->paste(['/from/a.mkv' => 1, '/from/b.mkv' => 1, '/from/c.mkv' => 1]);
        $this->onUpdate = fn (array $row) => $row['processed'] === self::MB && is_dir($this->root) && rename($this->root, $this->root . '-unmounted');
        try {
            $this->handle($paste);
        } finally {
            rename($this->root . '-unmounted', $this->root);
        }

        $row = $this->row();
        self::assertSame(['failed', 0, '1 of 3 copied'], [$row['status'], $row['errors_count'], $row['result']]);
        self::assertStringContainsString('is its disk mounted?', $row['error']);
    }

    /**
     * The queue gives the message again a day later. What a worker does right now is not touched.
     */
    public function testAMessageGivenAgain(): void
    {
        $paste = $this->paste(['/from/a.mkv' => 1]);
        $temporary = $this->root . '/to/.fm-uploads/' . str_replace('-', '', self::ID);
        $this->fs->dumpFile($temporary, 'half of a file');
        $progress = $this->pastes->of($paste);
        $progress->queue();
        $progress->start();

        ($this->handler)($paste);
        self::assertFileExists($temporary, 'Another worker is at work on it');

        // Nobody saved it for 10 minutes
        $this->states->clear();
        ($this->handler)($paste);
        self::assertSame(['.', '..'], scandir($this->root . '/to'), 'Nothing is copied any more');
    }

    /**
     * @param array<string, int> $files their size in MB, by their path
     */
    private function paste(array $files, bool $move = false): PasteFilesMessage
    {
        foreach ($files as $path => $size) {
            // A hole, which takes no room on the disk
            ftruncate(fopen($this->root . $path, 'wb'), $size * self::MB);
        }

        return new PasteFilesMessage(self::ID, ActivitySite::Videos, null, '/files', $this->root, 'videos', $move, array_map(static fn (int $size): int => $size * self::MB, $files), '/to', stat($this->root)['dev']);
    }

    private function handle(PasteFilesMessage $paste): void
    {
        $this->pastes->of($paste)->queue();
        ($this->handler)($paste);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        return $this->log->find(ActivitySite::Videos)[0];
    }
}
