<?php

namespace App\Tests\BooksBundle\Command;

use App\BooksBundle\Command\BooksCoversWarmupCommand;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookMetadata;
use App\BooksBundle\Repository\BookRepository;
use App\BooksBundle\Service\CoverWarmup;
use Doctrine\ORM\EntityManagerInterface;
use Liip\ImagineBundle\Exception\Binary\Loader\NotLoadableException;
use Liip\ImagineBundle\Service\FilterService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * books:covers:warmup run with CommandTester, the repository, LiipImagine's FilterService and the entity manager being
 * stubs that record their calls:
 * - without options it is a run of CoverWarmup (CoverWarmupTest), and it says how far the covers are;
 * - --filter keeps only the filters asked for, in id order, and an unknown one is refused before anything is generated.
 *   The images already cached are counted apart;
 * - --force asks LiipImagine to generate the images again, with both filters by default;
 * - a cover that cannot be generated is listed and the other books are still processed; the exit code is FAILURE as
 *   soon as one image failed;
 * - --book limits the run to one book, and fails for an unknown id or a book without a cover;
 * - the entity manager is cleared every 50 books.
 */
class BooksCoversWarmupCommandTest extends TestCase
{
    /** @var list<int> what findIdsWithCover() answers */
    private array $idsWithCover = [];

    /** @var array<int, Book> what find() answers */
    private array $books = [];

    /** @var array<string, true> "id:filter" already cached */
    private array $cachedImages = [];

    /** @var array<int, string> book id => error message of its cover */
    private array $brokenCovers = [];

    /** @var list<array{string, string, bool}> path, filter and force of every warmUpCache() call */
    private array $warmUps = [];

    private int $clears = 0;

    /** @var array<string, mixed> what the run of CoverWarmup answers */
    private array $run = [];

    private function tester(): CommandTester
    {
        $repository = $this->createStub(BookRepository::class);
        $repository->method('findIdsWithCover')->willReturnCallback(fn (): array => $this->idsWithCover);
        $repository->method('find')->willReturnCallback(fn (mixed $id): ?Book => $this->books[$id] ?? null);

        $filterService = $this->createStub(FilterService::class);
        $filterService->method('warmUpCache')->willReturnCallback(function (string $path, string $filter, ?string $resolver, bool $forced): bool {
            $this->assertNull($resolver);
            $this->warmUps[] = [$path, $filter, $forced];
            if (isset($this->brokenCovers[(int) $path])) {
                throw new NotLoadableException($this->brokenCovers[(int) $path]);
            }

            return $forced || !isset($this->cachedImages["$path:$filter"]);
        });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('clear')->willReturnCallback(function (): void {
            ++$this->clears;
        });

        $warmup = $this->createStub(CoverWarmup::class);
        $warmup->method('run')->willReturnCallback(fn (): array => $this->run);

        return new CommandTester(new BooksCoversWarmupCommand($repository, $filterService, $entityManager, $warmup));
    }

    private function book(int $id, bool $cover): Book
    {
        $book = (new Book())->setUrl("/Book $id.epub");
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, $id);
        $metadata = (new BookMetadata())->setCoverEntry($cover ? 'OEBPS/cover.jpg' : null, $cover ? 'abcd1234' : null);
        $book->setBookMetadata($metadata);

        return $this->books[$id] = $book;
    }

    /**
     * The output on one line, without the "!" that starts each line of a note, so that a message wrapped by the
     * console still matches.
     */
    private static function display(CommandTester $tester): string
    {
        $display = (string) preg_replace('/^\s*!\s/m', '', $tester->getDisplay());

        return (string) preg_replace('/\s+/', ' ', $display);
    }

    public function testWithoutOptionsItIsARunOfTheWorker(): void
    {
        $this->idsWithCover = [3, 5];
        $this->run = ['status' => 'queued', 'total' => 120, 'processed' => 80, 'errors' => [['id' => 5, 'path' => '/Gone.epub', 'library_id' => 1, 'shelf_id' => null, 'error' => 'The file is missing']], 'error' => null];
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute([]));

        $this->assertSame([], $this->warmUps, 'CoverWarmup makes them');
        $display = self::display($tester);
        $this->assertStringContainsString('/Gone.epub The file is missing', $display);
        $this->assertStringContainsString('40 image(s) left for the next run, which is queued.', $display);
        $this->assertStringContainsString('80 of 120 missing image(s) done, 1 error(s).', $display);
    }

    public function testTheImagesAlreadyCachedAreCountedApart(): void
    {
        $this->idsWithCover = [3, 5, 8];
        $this->cachedImages = ['5:books_thumb' => true];
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--filter' => ['books_thumb', 'books_cover']]));

        $this->assertSame([
            ['3', 'books_thumb', false], ['3', 'books_cover', false],
            ['5', 'books_thumb', false], ['5', 'books_cover', false],
            ['8', 'books_thumb', false], ['8', 'books_cover', false],
        ], $this->warmUps);
        $this->assertStringContainsString('3 book(s), filter(s) books_thumb, books_cover: 5 image(s) generated, 1 already cached, 0 error(s).', self::display($tester));
    }

    public function testOnlyTheFilterAskedFor(): void
    {
        $this->idsWithCover = [3, 5];
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--filter' => ['books_cover']]));

        $this->assertSame([['3', 'books_cover', false], ['5', 'books_cover', false]], $this->warmUps);
        $this->assertStringContainsString('filter(s) books_cover: 2 image(s) generated', self::display($tester));
    }

    public function testAFilterGivenTwiceRunsOnce(): void
    {
        $this->idsWithCover = [3];
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--filter' => ['books_thumb', 'books_thumb']]));

        $this->assertSame([['3', 'books_thumb', false]], $this->warmUps);
    }

    public function testAnUnknownFilterIsRefusedBeforeAnything(): void
    {
        $this->idsWithCover = [3];
        $tester = $this->tester();

        $this->assertSame(Command::INVALID, $tester->execute(['--filter' => ['books_thumb', 'thumbnail']]));

        $this->assertSame([], $this->warmUps);
        $this->assertStringContainsString('Unknown filter "thumbnail": use books_thumb or books_cover.', self::display($tester));
    }

    public function testForceGeneratesTheCachedImagesAgain(): void
    {
        $this->idsWithCover = [3];
        $this->cachedImages = ['3:books_thumb' => true, '3:books_cover' => true];
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--force' => true]));

        $this->assertSame([['3', 'books_thumb', true], ['3', 'books_cover', true]], $this->warmUps);
        $this->assertStringContainsString('2 image(s) generated, 0 already cached', self::display($tester));
    }

    public function testABrokenCoverIsReportedAndTheOthersAreProcessed(): void
    {
        $this->idsWithCover = [3, 5, 8];
        $this->brokenCovers = [5 => 'Cover image of book "5" is not a JPEG, PNG, GIF or WebP image (image/svg+xml)'];
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--filter' => ['books_thumb']]));

        $this->assertSame([['3', 'books_thumb', false], ['5', 'books_thumb', false], ['8', 'books_thumb', false]], $this->warmUps);
        $display = self::display($tester);
        $this->assertStringContainsString('1 image(s) could not be generated', $display);
        $this->assertStringContainsString('is not a JPEG, PNG, GIF or WebP image', $display);
        $this->assertStringContainsString('3 book(s), filter(s) books_thumb: 2 image(s) generated, 0 already cached, 1 error(s).', $display);
    }

    public function testOnlyTheBookAskedFor(): void
    {
        $this->idsWithCover = [3, 5, 8];
        $this->book(5, true);
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--book' => '5']));

        $this->assertSame([['5', 'books_thumb', false], ['5', 'books_cover', false]], $this->warmUps);
    }

    public function testAnUnknownBookIsAFailure(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--book' => '404']));

        $this->assertSame([], $this->warmUps);
        $this->assertStringContainsString('Book 404 not found.', self::display($tester));
    }

    public function testABookWithoutCoverIsAFailure(): void
    {
        $this->book(7, false);
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['--book' => '7']));

        $this->assertSame([], $this->warmUps);
        $this->assertStringContainsString('Book 7 has no cover.', self::display($tester));
    }

    public function testTheEntityManagerIsClearedEveryFiftyBooks(): void
    {
        $this->idsWithCover = range(1, 2 * BooksCoversWarmupCommand::CLEAR_EVERY + 20);
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--filter' => ['books_thumb']]));

        $this->assertCount(2 * BooksCoversWarmupCommand::CLEAR_EVERY + 20, $this->warmUps);
        $this->assertSame(2, $this->clears);
    }

    public function testNoBookWithACover(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $tester->execute(['--force' => true]));

        $this->assertSame([], $this->warmUps);
        $this->assertStringContainsString('0 book(s)', self::display($tester));
    }
}
