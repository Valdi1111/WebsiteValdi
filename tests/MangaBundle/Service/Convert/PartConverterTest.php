<?php

namespace App\Tests\MangaBundle\Service\Convert;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Exception\LibraryConflictException;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Message\ConvertPartsMessage;
use App\MangaBundle\MessageHandler\ConvertPartsMessageHandler;
use App\MangaBundle\Model\DiskState;
use App\MangaBundle\Model\Pages\ArchivePages;
use App\MangaBundle\Model\PartKind;
use App\MangaBundle\Service\Convert\CbrConverter;
use App\MangaBundle\Service\Convert\ConversionProgress;
use App\MangaBundle\Service\Convert\PartConverter;
use App\MangaBundle\Service\Convert\RarExtractor;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\ScanProgress;
use App\Tests\MangaBundle\MangaDatabaseTrait;
use App\Tests\MangaBundle\MangaFixture;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The conversion of the .cbr parts of a library: one for each message, its state, and the rows that go on with the .cbz.
 */
class PartConverterTest extends TestCase
{
    use FakeUnrarTrait;
    use MangaDatabaseTrait;

    private MangaFixture $fixture;
    private ConversionProgress $conversions;

    /** @var list<ConvertPartsMessage> the queue */
    private array $queue = [];

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->fixture = new MangaFixture();
        $this->tools = new MangaFixture();
        $this->library(1, $this->fixture->root);
        $this->conversions = new ConversionProgress(new ArrayAdapter());
        foreach (['A/Chapter 1.cbr', 'A/Chapter 2.cbr', 'B/Season 1/012.cbr'] as $name) {
            $this->fixture->file($name, self::rar($name));
        }
        $this->fixture->archive('A/Chapter 3.cbr', ['1.jpg', '2.jpg']);
        $this->scan();
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
        $this->tools->cleanup();
    }

    public function testWhichOnesAreToConvert(): void
    {
        $this->assertSame([ArchivePages::RAR, 0, true], [$this->part('Chapter 1.cbr')->getError(), $this->part('Chapter 1.cbr')->getPageCount(), $this->part('Chapter 1.cbr')->isConvertible()]);
        $this->assertSame([null, 2, false], [$this->part('Chapter 3.cbr')->getError(), $this->part('Chapter 3.cbr')->getPageCount(), $this->part('Chapter 3.cbr')->isConvertible()], 'It is a zip');
        $this->fixture->file('A/Chapter 4.zip', self::rar());
        $this->scan();
        $this->assertFalse($this->part('Chapter 4.zip')->isConvertible(), 'Only a .cbr');
        $this->fixture->remove('A/Chapter 1.cbr');
        $this->scan();
        $this->assertFalse($this->part('Chapter 1.cbr')->isConvertible(), 'It is not there');
    }

    public function testOnePartForEachMessage(): void
    {
        $part = $this->part('Season 1/012.cbr')->setKind(PartKind::Volume)->setLockedFields(['kind']);
        $this->save($progress = new Progress($part, new User())->read(1));
        $extractor = $this->unrar(['1.jpg' => MangaFixture::image('1'), '2.jpg' => MangaFixture::image('2')]);

        $conversion = $this->converter($extractor)->start($this->library(), array_values($this->parts));

        $this->assertSame(['queued', 3, 0], [$conversion['status'], $conversion['total'], $conversion['processed']], 'Not the one that can be read');
        $states = [];
        while ($this->queue !== []) {
            $this->assertCount(1, $this->queue, 'The other tasks of the worker get their turn');
            $this->handle($extractor);
            $state = $this->conversions->of($this->library())->get();
            $states[] = [$state['id'] === $conversion['id'], $state['status'], $state['processed'], $state['errors']];
        }

        $this->assertSame([[true, 'running', 1, []], [true, 'running', 2, []], [true, 'completed', 3, []]], $states);
        $this->assertSame(['Chapter 1.cbz', 'Chapter 2.cbz', 'Chapter 3.cbr', 'Season 1/012.cbz'], $this->paths());
        $this->assertSame(['Season 1/012.cbz', 2, null, PartKind::Volume], [$part->getPath(), $part->getPageCount(), $part->getError(), $part->getKind()], 'The same row');
        $this->assertSame([$part->getId() => $progress], $this->progress);
        $this->assertFileDoesNotExist($this->fixture->root . '/B/Season 1/012.cbr');
        $scan = $this->scan();
        $this->assertSame([0, 0, 0], [$scan['added'], $scan['updated'], $scan['missing']]);
    }

    public function testAnErrorDoesNotStopTheOthers(): void
    {
        $extractor = $this->unrar(['1.jpg' => MangaFixture::image()], "grep -q 'Chapter 1' \"$6\" && exit 3\nexit 0");
        $this->converter($extractor)->start($this->library(), [$this->part('Chapter 1.cbr'), $this->part('Chapter 2.cbr')]);

        $this->handle($extractor);
        $this->handle($extractor);

        $conversion = $this->conversions->of($this->library())->get();
        $this->assertSame(['completed', 2], [$conversion['status'], $conversion['processed']]);
        $this->assertSame([['series' => 'A', 'part' => 'Chapter 1', 'error' => 'The archive is damaged, or cannot be extracted (unrar ended with the code 3).']], $conversion['errors']);
        $this->assertTrue($this->part('Chapter 1.cbr')->isConvertible());
        $this->assertNull($this->part('Chapter 2.cbz')->getError());
    }

    /**
     * As a database that goes away for a moment: the .cbz is there, and its row is not written.
     */
    public function testAnUnexpectedErrorDoesNotStopTheOthers(): void
    {
        $extractor = $this->unrar(['1.jpg' => MangaFixture::image()]);
        $this->converter($extractor)->start($this->library(), [$this->part('Chapter 1.cbr'), $this->part('Chapter 2.cbr')]);
        $this->flushError = new \LogicException('The connection is gone, with its password');

        $this->handle($extractor);
        $this->assertCount(1, $this->queue, 'The next one goes on');
        $this->flushError = null;
        $this->handle($extractor);

        $conversion = $this->conversions->of($this->library())->get();
        $this->assertSame(['completed', 2], [$conversion['status'], $conversion['processed']]);
        $this->assertSame([['series' => 'A', 'part' => 'Chapter 1', 'error' => 'Its conversion failed: the reason is in the log of the site.']], $conversion['errors']);
        $this->assertStringContainsString('password', implode($this->logged));
        $this->assertNull($this->part('Chapter 2.cbz')->getError());
    }

    /**
     * The scan cannot tell which one the .cbr became: the converter knows.
     */
    public function testAFolderWithTheSameName(): void
    {
        $this->fixture->folder('A/Chapter 1', ['1.jpg']);
        $this->scan();
        $part = $this->part('Chapter 1.cbr');
        $extractor = $this->unrar(['1.jpg' => MangaFixture::image()]);
        $this->converter($extractor)->start($this->library(), [$part]);

        $this->handle($extractor);

        $this->assertSame('Chapter 1.cbz', $part->getPath());
        $this->assertCount(5, $this->parts);
    }

    public function testARowOfAnOldCbzWithTheSameName(): void
    {
        $this->fixture->archive('A/Chapter 1.cbz', ['1.jpg']);
        $this->scan();
        $this->fixture->remove('A/Chapter 1.cbz');
        // As the row of a file that went before the .cbr came
        array_walk($this->parts, static fn (Part $part) => $part->getPath() === 'Chapter 1.cbz' ? $part->setState(DiskState::Missing) : null);
        $part = $this->part('Chapter 1.cbr');
        $extractor = $this->unrar(['1.jpg' => MangaFixture::image()]);
        $this->converter($extractor)->start($this->library(), [$part]);

        $this->handle($extractor);

        $this->assertSame([], $this->conversions->of($this->library())->get()['errors']);
        $this->assertSame(['Chapter 1.cbz', 'Chapter 2.cbr', 'Chapter 3.cbr', 'Season 1/012.cbr'], $this->paths());
        $this->assertSame('Chapter 1.cbz', $part->getPath());
    }

    public function testWhatChangedWhileItWaited(): void
    {
        $extractor = $this->unrar(['1.jpg' => MangaFixture::image()]);
        $removed = $this->part('Chapter 1.cbr');
        $this->converter($extractor)->start($this->library(), [$removed, $this->part('Chapter 2.cbr')]);
        unset($this->parts[$removed->getId()]);
        // Its state expired: the parts are converted all the same
        $this->conversions->of($this->library())->save(['id' => 'another one', 'status' => 'completed', 'total' => 0, 'processed' => 0, 'errors' => [], 'error' => null]);

        $this->handle($extractor);
        $this->handle($extractor);

        $this->assertFileExists($this->fixture->root . '/A/Chapter 1.cbr');
        $this->assertNull($this->part('Chapter 2.cbz')->getError());
        $this->assertSame(['another one', 0], [$this->conversions->of($this->library())->get()['id'], $this->conversions->of($this->library())->get()['processed']]);

        $this->queue = [new ConvertPartsMessage(1, 'x', [$this->part('Season 1/012.cbr')->getId()])];
        $this->libraries = [];
        $this->handle($extractor);
        $this->assertSame([], $this->queue, 'The library was deleted');
    }

    public function testWhatIsRefused(): void
    {
        $extractor = $this->unrar([]);
        $parts = [$this->part('Chapter 1.cbr')];
        foreach ([
            [$extractor, [$this->part('Chapter 3.cbr')], 'There is nothing to convert: only a .cbr that is a RAR archive needs it.'],
            [new RarExtractor('/nothing/unrar'), $parts, 'The program "unrar" is not installed on the server: a .cbr cannot be converted without it.'],
        ] as [$with, $selected, $message]) {
            try {
                $this->converter($with)->start($this->library(), $selected);
                $this->fail($message);
            } catch (MangaException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
        $this->assertSame([null, []], [$this->conversions->of($this->library())->get(), $this->queue]);

        $this->converter($extractor)->start($this->library(), $parts);
        $this->expectException(LibraryConflictException::class);
        $this->converter($extractor)->start($this->library(), $parts);
    }

    private function converter(RarExtractor $extractor): PartConverter
    {
        return new PartConverter(new CbrConverter($extractor), $extractor, $this->conversions, new MangaFolder(), $this->scanner(new ScanProgress(new ArrayAdapter())), $this->partRepository(), $this->entityManager(), $this->bus(), $this->logger());
    }

    private function logger(): LoggerInterface
    {
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('error')->willReturnCallback(function (string $message, array $context): void {
            $this->logged[] = $message . $context['exception']->getMessage();
        });

        return $logger;
    }

    private function handle(RarExtractor $extractor): void
    {
        new ConvertPartsMessageHandler($this->converter($extractor), $this->bus())(array_shift($this->queue));
    }

    private function bus(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (ConvertPartsMessage $message): Envelope {
            $this->queue[] = $message;

            return new Envelope($message);
        });

        return $bus;
    }

    /**
     * @return array<string, mixed>
     */
    private function scan(): array
    {
        clearstatcache();

        return $this->scanner(new ScanProgress(new ArrayAdapter()))->scan($this->library());
    }

    private function part(string $path): Part
    {
        return array_find($this->parts, static fn (Part $part): bool => $part->getPath() === $path) ?? $this->fail("No part $path");
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        $paths = array_map(static fn (Part $part): string => $part->getPath(), $this->parts);
        sort($paths, SORT_STRING);

        return $paths;
    }
}
