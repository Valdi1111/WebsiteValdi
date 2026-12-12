<?php

namespace App\Tests\BooksBundle\Controller;

use App\BooksBundle\Controller\ApiBookEditorMetadataController;
use App\BooksBundle\Controller\ApiBookEditorTocController;
use App\BooksBundle\Entity\Book;
use App\BooksBundle\Entity\Library;
use App\BooksBundle\Model\Api\EditorMetadataInput;
use App\BooksBundle\Model\Api\EditorTocInput;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Editor\BookEditor;
use App\BooksBundle\Service\Editor\EpubMetadataEditor;
use App\BooksBundle\Service\Editor\EpubTocEditor;
use App\Tests\BooksBundle\Epub\EpubFixture;
use App\Tests\BooksBundle\Service\Editor\MetadataBooks;
use App\Tests\BooksBundle\Service\Editor\TocBooks;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The routes of the metadata and table of contents tools (README §6.12) on a real working copy: BookEditor is replaced
 * by a stub that hands the copy to the services, as inspect() and change() do (BookEditorTest covers them). A book of
 * another library is "not found"; the reads go through inspect(), the writes through change() and answer what it
 * answers ({result, changed, state}); an old etag is a 409 etag_mismatch, a refused change a 422.
 *
 * The actions are called directly, like the other controller tests: a WebTestCase would need a database.
 */
class ApiBookEditorMetadataTocControllerTest extends TestCase
{
    private EpubFixture $fixture;
    private Library $library;
    private Book $book;
    private ?EpubWorkingCopy $copy = null;
    private ?EpubPackage $package = null;

    /** @var list<string> */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->library = (new Library())->setName('Test')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($this->library, 3);
        $this->book = (new Book())->setUrl('/Book.epub')->setLibrary($this->library);
        (new \ReflectionProperty(Book::class, 'id'))->setValue($this->book, 5);
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testABookOfAnotherLibraryIsNotFound(): void
    {
        $other = (new Library())->setName('Other')->setBasePath('/tmp');
        (new \ReflectionProperty(Library::class, 'id'))->setValue($other, 4);
        $book = (new Book())->setUrl('/Book.epub')->setLibrary($other);

        $this->assertStatus(404, fn () => $this->metadataController()->read($book));
        $this->assertStatus(404, fn () => $this->tocController()->read($book));
        $this->assertSame([], $this->calls);
    }

    public function testTheMetadataAreReadAndWrittenThroughTheEditor(): void
    {
        [$this->copy, $this->package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());

        $read = $this->data($this->metadataController()->read($this->book));
        $this->assertSame('The Book', $read['title']);

        $response = $this->metadataController()->write($this->book, new EditorMetadataInput(
            etag: $read['etag'],
            title: 'Renamed',
            creators: $read['creators'],
            contributors: $read['contributors'],
            languages: $read['languages'],
            identifiers: array_map(static fn (array $identifier): array => ['index' => $identifier['index'], 'value' => $identifier['value'], 'scheme' => $identifier['scheme']], $read['identifiers']),
        ));

        $this->assertSame(200, $response->getStatusCode());
        $data = $this->data($response);
        $this->assertSame('Renamed', $data['result']['title']);
        $this->assertNull($data['result']['publisher']);
        $this->assertSame([['path' => MetadataBooks::OPF_PATH, 'etag' => $data['result']['etag']]], $data['changed']);
        $this->assertSame(['inspect', 'change metadata'], $this->calls);
    }

    public function testANewUniqueIdentifierChangesTheNcxInTheSameChange(): void
    {
        [$this->copy, $this->package] = MetadataBooks::open($this->fixture, MetadataBooks::epub2(), [MetadataBooks::NCX_PATH => MetadataBooks::ncx()]);
        $read = $this->data($this->metadataController()->read($this->book));
        $identifiers = array_map(static fn (array $identifier): array => ['index' => $identifier['index'], 'value' => $identifier['value'], 'scheme' => $identifier['scheme']], $read['identifiers']);
        $identifiers[0]['value'] = 'new-uid';

        $data = $this->data($this->metadataController()->write($this->book, new EditorMetadataInput(
            etag: $read['etag'],
            title: $read['title'],
            creators: $read['creators'],
            contributors: $read['contributors'],
            languages: $read['languages'],
            date: $read['date'],
            identifiers: $identifiers,
            series: $read['series'],
            seriesIndex: $read['series_index'],
        )));

        // Both files, so that the editor reloads the tab of each
        $this->assertSame([MetadataBooks::OPF_PATH, MetadataBooks::NCX_PATH], array_column($data['changed'], 'path'));
        $this->assertStringContainsString('<meta name="dtb:uid" content="new-uid"/>', file_get_contents($this->copy->pathOf(MetadataBooks::NCX_PATH)));
    }

    public function testAnOldEtagIsA409AndARefusedChangeA422(): void
    {
        [$this->copy, $this->package] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());
        $read = $this->data($this->metadataController()->read($this->book));
        $input = static fn (string $etag, array $identifiers): EditorMetadataInput => new EditorMetadataInput(etag: $etag, title: 'T', creators: $read['creators'], languages: $read['languages'], identifiers: $identifiers);

        $response = $this->metadataController()->write($this->book, $input(sha1('old'), [['index' => 0, 'value' => MetadataBooks::UUID]]));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('etag_mismatch', $this->data($response)['reason']);

        // The unique identifier left out
        $this->assertStatus(422, fn () => $this->metadataController()->write($this->book, $input($read['etag'], [['index' => 1, 'value' => 'urn:isbn:9780000000002']])));
        $this->assertSame([], $this->copy->getWrittenNames());
    }

    public function testAPackageThatDoesNotParseIsA422(): void
    {
        [$this->copy] = MetadataBooks::open($this->fixture, MetadataBooks::epub3());
        $this->package = null;

        $this->assertStatus(422, fn () => $this->metadataController()->read($this->book));
        $this->assertStatus(422, fn () => $this->tocController()->read($this->book));
    }

    public function testTheTableOfContentsIsReadProposedAndWritten(): void
    {
        [$this->copy, $this->package] = TocBooks::openEpub3($this->fixture);
        $controller = $this->tocController();

        $toc = $this->data($controller->read($this->book));
        $this->assertSame('nav', $toc['source']);
        $proposal = $this->data($controller->generate($this->book));
        $this->assertSame('Chapter One', $proposal['headings'][0]['title']);
        $anchors = $this->data($controller->anchors($this->book, 'OEBPS/Text/chapter1.xhtml'));
        $this->assertSame(['toc-1', 'sec'], array_column($anchors['anchors'], 'id'));
        $this->assertStatus(404, fn () => $controller->anchors($this->book, 'OEBPS/Text/none.xhtml'));

        $data = $this->data($controller->write($this->book, new EditorTocInput($toc['etag'], [
            ['title' => 'One', 'path' => TocBooks::CHAPTER_1, 'fragment' => 'toc-2', 'depth' => 1, 'heading_index' => 0, 'heading_text' => 'Chapter One'],
        ])));

        $this->assertSame([TocBooks::CHAPTER_1, TocBooks::NAV, TocBooks::NCX], array_column($data['changed'], 'path'));
        $this->assertSame([['path' => TocBooks::CHAPTER_1, 'id' => 'toc-2']], $data['result']['ids_added']);
        $this->assertSame('One', $data['result']['toc']['entries'][0]['title']);
        $this->assertSame(['inspect', 'inspect', 'inspect', 'inspect', 'change toc'], $this->calls);
    }

    public function testATableOfContentsThatCannotBeWrittenIsA409OrA422(): void
    {
        [$this->copy, $this->package] = TocBooks::openEpub3($this->fixture);
        $toc = $this->data($this->tocController()->read($this->book));

        $response = $this->tocController()->write($this->book, new EditorTocInput(sha1('old'), [['title' => 'One', 'path' => TocBooks::CHAPTER_1, 'depth' => 1]]));
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('etag_mismatch', $this->data($response)['reason']);

        $this->assertStatus(422, fn () => $this->tocController()->write($this->book, new EditorTocInput($toc['etag'], [['title' => 'One', 'path' => TocBooks::CHAPTER_1, 'depth' => 2]])));
        $this->assertSame([], $this->copy->getWrittenNames());
    }

    private function metadataController(): ApiBookEditorMetadataController
    {
        $controller = new ApiBookEditorMetadataController($this->editor(), new EpubMetadataEditor(new MockClock()));
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller;
    }

    private function tocController(): ApiBookEditorTocController
    {
        $controller = new ApiBookEditorTocController($this->editor(), new EpubTocEditor());
        $controller->setLibrary($this->library);
        $controller->setContainer(new Container());

        return $controller;
    }

    /**
     * BookEditor as far as the tools see it: inspect() and change() hand the working copy and its package to the
     * tool; change() answers {result, changed, state} with the files the tool wrote.
     */
    private function editor(): BookEditor
    {
        $editor = $this->createStub(BookEditor::class);
        $editor->method('inspect')->willReturnCallback(function (Book $book, callable $read): mixed {
            $this->calls[] = 'inspect';

            return $read($this->copy, $this->package);
        });
        $editor->method('change')->willReturnCallback(function (Book $book, string $operation, callable $change): array {
            $this->calls[] = 'change ' . $operation;
            $result = $change($this->copy, $this->package);
            $changed = array_map(fn (string $name): array => ['path' => $name, 'etag' => (string) $this->copy->currentSha1($name)], $this->copy->getWrittenNames());

            return ['result' => $result, 'changed' => $changed, 'state' => ['book_id' => 5]];
        });

        return $editor;
    }

    private function data(Response $response): array
    {
        return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function assertStatus(int $status, callable $action): void
    {
        try {
            $response = $action();
            $this->assertSame($status, $response->getStatusCode());
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode(), $e->getMessage());
        }
    }
}
