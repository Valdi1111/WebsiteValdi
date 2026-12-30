<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\Library;
use App\BooksBundle\Service\BooksOperationProgress;
use App\BooksBundle\Service\CoverProgress;
use App\BooksBundle\Service\Release\ReleaseCheckProgress;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityLog;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Mercure\HubInterface;

/**
 * What the panel says of each operation of the books: its name, its library, how it ended, and what is left to look at.
 */
class OperationsInThePanelTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<BooksOperationProgress>, array<string, mixed>, list<mixed>, list<mixed>}>
     *         the operation, its run, the key, the title, the library, the link and the result, then the details
     */
    public static function operations(): iterable
    {
        $library = ['id' => 9, 'name' => 'Novels'];

        yield 'a check for new volumes' => [
            ReleaseCheckProgress::class,
            ['processed' => 40, 'with_new' => 3, 'unlinked' => [['id' => 5, 'name' => 'World End']], 'errors' => [['id' => 6, 'name' => 'Broken']]],
            ['books.releases.9', 'New volumes', $library, '/libraries/9/shelves', '40 shelves checked, 3 with new volumes, 1 without a series'],
            [
                ['title' => 'No series found on RanobeDB, set it in "Edit"', 'items' => [['text' => 'World End', 'link' => '/libraries/9/shelves/5']]],
                ['title' => 'RanobeDB answered with an error, try again later', 'items' => [['text' => 'Broken', 'link' => '/libraries/9/shelves/6']]],
            ],
        ];
        yield 'a check that finds nothing' => [
            ReleaseCheckProgress::class,
            ['processed' => 1],
            ['books.releases.9', 'New volumes', $library, '/libraries/9/shelves', '1 shelf checked'],
            [],
        ];
        yield 'the covers of every library' => [
            CoverProgress::class,
            ['processed' => 40, 'errors' => [
                ['id' => 4, 'path' => '/Saga/Vol 1.epub', 'library_id' => 9, 'shelf_id' => 5, 'error' => 'No file'],
                ['id' => 7, 'path' => '/Vol 2.epub', 'library_id' => 9, 'shelf_id' => null, 'error' => 'Not an image'],
            ]],
            ['books.covers', 'Covers', null, null, '38 made'],
            [['title' => 'Errors', 'items' => [
                ['text' => '/Saga/Vol 1.epub: No file', 'link' => '/libraries/9/shelves/5'],
                ['text' => '/Vol 2.epub: Not an image', 'link' => '/libraries/9/shelves/none'],
            ]]],
        ];
    }

    /**
     * @param class-string<BooksOperationProgress> $class
     * @param array<string, mixed>                 $run
     * @param list<mixed>                          $row
     * @param list<mixed>                          $details
     */
    #[DataProvider('operations')]
    public function testARunThatEnded(string $class, array $run, array $row, array $details): void
    {
        $log = new ActivityLog(new ArrayAdapter(), new LockFactory(new InMemoryStore()), new Clock());
        $progress = new $class(new ArrayAdapter(), new ActivityPublisher($log, $this->createStub(HubInterface::class), new Clock(), new NullLogger()));
        if ($progress instanceof ReleaseCheckProgress) {
            $library = new Library()->setName('Novels');
            new \ReflectionProperty(Library::class, 'id')->setValue($library, 9);
            $progress = $progress->of($library);
        }

        $progress->save(['status' => 'completed'] + $run + $progress->start());

        [$shown] = $log->find(ActivitySite::Books);
        $this->assertSame($row, [$shown['key'], $shown['title'], $shown['library'], $shown['link'], $shown['result']]);
        $this->assertSame($details !== [], $shown['has_details']);
        $this->assertSame($details, $log->details(ActivitySite::Books, $shown['id']) ?? []);
    }
}
