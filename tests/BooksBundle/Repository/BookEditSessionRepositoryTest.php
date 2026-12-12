<?php

namespace App\Tests\BooksBundle\Repository;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\BookEditSession;
use App\BooksBundle\Repository\BookEditSessionRepository;
use App\Tests\CoreBundle\Doctrine\RepositoryDqlTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The editor session queries, as Doctrine reads them, without a database: the "dirty" update touches only the flag
 * and the time, the dirty ids come from one query, and the annotations without anchor are counted per kind. Every
 * DQL must compile against the mapping, without deprecation.
 */
class BookEditSessionRepositoryTest extends KernelTestCase
{
    use RepositoryDqlTrait;

    public function testMarkDirtyUpdatesOnlyTheFlagAndTheTime(): void
    {
        $repository = new BookEditSessionRepository($this->recordingRegistry(BookEditSession::class));

        $repository->markDirty(self::book());

        $this->assertCount(1, $this->recordedDql);
        $compiled = $this->compileDql($this->recordedDql[0]);
        $this->assertStringStartsWith('UPDATE book_edit_session SET dirty = 1, updated = ?', $compiled['sql']);
        $this->assertStringContainsString('WHERE book_id = ?', $compiled['sql']);
        $this->assertSame([], $compiled['deprecations']);
    }

    public function testTheDirtyIdsComeFromOneQuery(): void
    {
        $repository = new BookEditSessionRepository($this->recordingRegistry(BookEditSession::class));

        $this->assertSame([], $repository->findDirtyBookIds());

        $this->assertCount(1, $this->recordedDql);
        $compiled = $this->compileDql($this->recordedDql[0]);
        $this->assertStringContainsString('FROM book_edit_session', $compiled['sql']);
        $this->assertStringContainsString('dirty = 1', $compiled['sql']);
        $this->assertSame([], $compiled['deprecations']);
    }

    public function testAnnotationsWithoutAnchorAreCountedPerKind(): void
    {
        $repository = new BookEditSessionRepository($this->recordingRegistry(BookEditSession::class));

        $this->assertSame(['bookmarks' => 0, 'notes' => 0, 'positions' => 0], $repository->countWithoutAnchor(self::book()));

        $this->assertCount(3, $this->recordedDql);
        $tables = [];
        foreach ($this->recordedDql as $dql) {
            $compiled = $this->compileDql($dql);
            $this->assertStringContainsString('section_href IS NULL', $compiled['sql']);
            $this->assertSame([], $compiled['deprecations']);
            preg_match('/FROM (\w+)/', $compiled['sql'], $match);
            $tables[] = $match[1];
        }
        $this->assertSame(['book_bookmark', 'book_note', 'book_progress'], $tables);
        $this->assertStringContainsString('position IS NOT NULL', $this->compileDql($this->recordedDql[2])['sql']);
    }

    public function testTheAnchorsOfRenamedFilesFollowThemInOneUpdatePerTable(): void
    {
        $repository = new BookEditSessionRepository($this->recordingRegistry(BookEditSession::class));

        // A swap: one UPDATE per rename would move the anchors of a.xhtml to b.xhtml, then all of them back
        $repository->renameSectionHrefs(self::book(), ['OEBPS/a.xhtml' => 'OEBPS/b.xhtml', 'OEBPS/b.xhtml' => 'OEBPS/a.xhtml', 'OEBPS/c#1.xhtml' => 'OEBPS/Text/c.xhtml']);

        $this->assertCount(3, $this->recordedDql);
        $tables = [];
        foreach ($this->recordedDql as $dql) {
            $compiled = $this->compileDql($dql);
            $this->assertSame([], $compiled['deprecations']);
            $this->assertMatchesRegularExpression('/^UPDATE (\w+) SET section_href = CASE WHEN section_href = \? THEN \? /', $compiled['sql']);
            $this->assertMatchesRegularExpression('/ELSE section_href END WHERE book_id = \? AND section_href IN \(\?\)$/', $compiled['sql']);
            preg_match('/^UPDATE (\w+)/', $compiled['sql'], $match);
            $tables[] = $match[1];
        }
        $this->assertSame(['book_bookmark', 'book_note', 'book_progress'], $tables);
        // Four WHEN: the two names of the swap, and the two forms of "c#1.xhtml" (as named, and as foliate keeps it)
        $this->assertSame(4, substr_count($this->recordedDql[0], 'WHEN'));
    }

    public function testNoRenameNoQuery(): void
    {
        $repository = new BookEditSessionRepository($this->recordingRegistry(BookEditSession::class));

        $this->assertSame(0, $repository->renameSectionHrefs(self::book(), []));
        $this->assertSame([], $this->recordedDql);
    }

    public function testTheSectionHrefIsTheEntryNameAsFoliateDecodesIt(): void
    {
        $this->assertSame('OEBPS/Text/Chapter ü 3.xhtml', BookEditSessionRepository::sectionHrefOf('OEBPS/Text/Chapter ü 3.xhtml'));
        $this->assertSame('OEBPS/a%23b.xhtml', BookEditSessionRepository::sectionHrefOf('OEBPS/a#b.xhtml'));
    }

    private static function book(): Book
    {
        $book = new Book();
        (new \ReflectionProperty(Book::class, 'id'))->setValue($book, 5);

        return $book;
    }
}
