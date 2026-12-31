<?php

namespace App\Tests\CoreBundle\MessageHandler\FileManager;

use App\CoreBundle\Message\FileManager\ExtractArchiveMessage;
use App\CoreBundle\MessageHandler\FileManager\ExtractArchiveMessageHandler;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\FileManager\ArchiveExtractor;
use App\CoreBundle\Service\FileManager\ExtractProgress;
use App\CoreBundle\Service\FileManager\FileMover;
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
 * An extraction on the worker, as the panel shows it: its steps, why it failed, "Stop", and a message that is given again
 * after a worker was killed.
 */
class ExtractArchiveMessageHandlerTest extends TestCase
{
    private const string ID = '0b7a3f0e-5f0c-4a55-9d0a-3d0f6a1c2b11';

    private string $root;
    private Filesystem $fs;
    private ArrayAdapter $states;
    private ActivityLog $log;
    private ExtractProgress $extractions;
    private ExtractArchiveMessageHandler $handler;
    private ExtractArchiveMessage $message;

    /** @var list<array<string, mixed>> the rows that the open pages got */
    private array $told = [];
    /** @var (\Closure(array<string, mixed>): mixed)|null called with each of them */
    private ?\Closure $onUpdate = null;

    protected function setUp(): void
    {
        $this->fs = new Filesystem();
        $this->root = sys_get_temp_dir() . '/core-extract-' . bin2hex(random_bytes(4));
        $this->fs->mkdir($this->root);
        $this->message = new ExtractArchiveMessage(self::ID, ActivitySite::Videos, null, '/files', $this->root, '/a.zip');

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
        $this->extractions = new ExtractProgress($this->states = new ArrayAdapter(), new ActivityPublisher($this->log, $hub, $clock, new NullLogger()));
        $mover = new FileMover($locks, new InMemoryOpenedFileRepository(), new InMemoryFileTagRepository()->service(), new NullLogger());
        $this->handler = new ExtractArchiveMessageHandler(new ArchiveExtractor($mover, new NullLogger()), $this->extractions, $this->log);
    }

    protected function tearDown(): void
    {
        $this->fs->remove($this->root);
    }

    public function testTheStepsAreOfOneHundredthAtLeast(): void
    {
        $this->archive(['a.bin' => 5000, ...array_fill_keys(array_map(static fn (int $i): string => "small/$i.txt", range(1, 50)), 1), 'z.bin' => 4950]);

        $this->handle();

        self::assertSame([
            ['queued', 0, 0], ['running', 0, 0],
            ['running', 0, 10000], ['running', 5000, 10000], ['completed', 10000, 10000],
        ], array_map(static fn (array $row): array => [$row['status'], $row['processed'], $row['total']], $this->told));
        self::assertSame(['a', 'a.zip'], $this->names());
    }

    public function testWhyItFailed(): void
    {
        $this->fs->dumpFile($this->root . '/a.zip', 'plain text');

        $this->handle();

        $row = $this->row();
        self::assertSame(['failed', 'It is damaged, or it is not a zip archive.', '/files', false], [$row['status'], $row['error'], $row['link'], $row['has_details']]);
        self::assertSame(['a.zip'], $this->names());
    }

    public function testStoppedInTheMiddle(): void
    {
        $this->archive(['a.bin' => 100, 'b.bin' => 100, 'c.bin' => 100]);
        $this->onUpdate = fn (array $row): bool => $row['processed'] === 100 && $this->log->stop(ActivitySite::Videos, self::ID);

        $this->handle();

        self::assertSame(['stopped', 100, 300, null], [$this->row()['status'], $this->row()['processed'], $this->row()['total'], $this->row()['error']]);
        self::assertSame(['a.zip'], $this->names());
    }

    public function testStoppedWhileItWaits(): void
    {
        $this->archive(['a.bin' => 100]);
        $this->extractions->of($this->message)->queue();
        self::assertTrue($this->log->stop(ActivitySite::Videos, self::ID));

        ($this->handler)($this->message);

        self::assertSame(['stopped', null], [$this->row()['status'], $this->row()['started_at']]);
        self::assertSame(['a.zip'], $this->names());
    }

    /**
     * The queue gives the message again a day later. What a worker does right now is not touched.
     */
    public function testAMessageGivenAgain(): void
    {
        $this->archive(['a.bin' => 100]);
        $this->fs->dumpFile($this->root . '/.fm-uploads/' . str_replace('-', '', self::ID) . '/Saga/a.bin', 'half of a file');
        $progress = $this->extractions->of($this->message);
        $progress->queue();
        $progress->start();

        ($this->handler)($this->message);
        self::assertSame(['.fm-uploads', 'a.zip'], $this->names(), 'Another worker is at work on it');

        // Nobody saved it for 10 minutes
        $this->states->clear();
        ($this->handler)($this->message);
        self::assertSame(['a.zip'], $this->names(), 'It is not extracted any more');
    }

    /**
     * @param array<string, int> $files their size by their name
     */
    private function archive(array $files): void
    {
        $zip = new \ZipArchive();
        $zip->open($this->root . '/a.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($files as $name => $size) {
            $zip->addFromString($name, str_repeat('x', $size));
        }
        $zip->close();
    }

    private function handle(): void
    {
        $this->extractions->of($this->message)->queue();
        ($this->handler)($this->message);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(): array
    {
        return $this->log->find(ActivitySite::Videos)[0];
    }

    /**
     * @return list<string>
     */
    private function names(): array
    {
        return array_values(array_diff(scandir($this->root), ['.', '..']));
    }
}
